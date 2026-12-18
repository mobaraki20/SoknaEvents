"""Exact disposable CRM v7 clean install, scoped identity, and encrypted restore.
No production authorization or upgrade qualification is implied.
"""
import hashlib,json,os,uuid,urllib.parse
from datetime import datetime,timedelta
from pathlib import Path
from zoneinfo import ZoneInfo
from test_standalone_v3 import exercise,restore_exercise

def exercise_worker_v7(private,php,env,api,events,request,host,path,auth,cfg,check,restore_automatic):
    """Actual fixed CLI worker on a populated, exact, disposable v7 install.
    The separate DB lock is on a table not used by v7's pre-capture validation.
    Preserve the existing manual independent restore; verify the new automatic
    export independently with the product's exact snapshot validator.
    """
    import pwd,select,subprocess as sp,time,tempfile,zipfile
    assert os.geteuid()==0 and os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('SOKNA_DISPOSABLE_DB')=='YES'
    assert private.resolve()==private and private.parent.parent==Path('/home') and private.parent.name.startswith('sokna-zip-qa-') and private.name.startswith('sokna-events-private-')
    db=json.loads((private/'config.json').read_text());schema=db['schema']
    assert db['db']['db_name']=='sz_crm_clean' and db['db']['db_user']=='sz_qa' and db['db']['db_host']=='127.0.0.1' and schema=='51d3298691c9a52240f370dc54b8117e5ea769d82fdff54115688c40ec31d3d3'
    u=pwd.getpwnam('www-data');as_worker={'user':u.pw_uid,'group':u.pw_gid,'extra_groups':[]}
    store=private/'backups';core=private/'core';worker_entry=private/'control/worker.php'
    assert worker_entry.is_file() and not worker_entry.is_symlink() and (core/'schema.sql').is_file()
    sha=lambda p:hashlib.sha256(p.read_bytes()).hexdigest()
    load=r'require $argv[1]."/core/TransactionCore.php";require $argv[1]."/core/Installer.php";require $argv[1]."/core/BackupWorker.php";'
    def status():
        return json.loads(sp.check_output([*php,'-r',load+r'echo json_encode(\SoknaEvents\Recovery\BackupWorker::status($argv[1]),JSON_THROW_ON_ERROR);',str(private)],env=env,timeout=10,**as_worker))
    def run_worker():
        r=sp.run([*php,str(worker_entry)],env=env,capture_output=True,text=True,timeout=90,**as_worker)
        assert r.returncode==0 and r.stdout.strip()=='completed',(r.returncode,r.stdout,r.stderr)
    initial={p.name:sha(p) for p in store.iterdir() if p.is_file()}
    assert not list(store.glob('work-*')) and all(json.loads(p.read_text())['kind']!='automatic' for p in store.glob('sokna-backup-*.skb.json'))
    run_worker();assert status()['automatic_export_available'] and status()['worker_active']
    assert all(sha(store/n)==h for n,h in initial.items())
    # Only scheduling metadata of the newly generated synthetic automatic receipt
    # is aged; archive bytes and the business DB are untouched.
    auto=[p for p in store.glob('sokna-backup-*.skb.json') if json.loads(p.read_text())['kind']=='automatic']
    assert len(auto)==1;old=json.loads(auto[0].read_text());assert old['schema']==schema
    old['created_at']=min(old['created_at'],int(time.time())-22000);auto[0].write_text(json.dumps(old))
    before={p.name:sha(p) for p in store.iterdir() if p.is_file()};vault=sha(private/'backup-vault.json')
    # brand_profiles is not read by validateBusiness; the worker has already
    # streamed populated reservation rows when it blocks on this actual table.
    lock=r'$i=new \SoknaEvents\Install\Installer($argv[1]);$cfg=$i->readPrivate("config.json");[$p]=$i::installedConnection($cfg,$argv[1]."/core/schema.sql");if($p->query("SELECT DATABASE()")->fetchColumn()!=="sz_crm_clean")throw new RuntimeException("fixture only");$p->exec("LOCK TABLES brand_profiles WRITE");echo "READY\n";fflush(STDOUT);fgets(STDIN);$p->exec("UNLOCK TABLES");'
    blocker=sp.Popen([*php,'-r',load+lock,str(private)],env=env,stdin=sp.PIPE,stdout=sp.PIPE,stderr=sp.PIPE,text=True,**as_worker)
    child=None;abandoned=None
    try:
        ready=select.select([blocker.stdout],[],[],10)[0] and blocker.stdout.readline().strip()=='READY'
        if not ready:
            # Never include DB credentials or raw connection exceptions.
            raise AssertionError(f'v7 fixture lock readiness failed; blocker exit={blocker.poll()}')
        child=sp.Popen([*php,str(worker_entry)],env=env,stdout=sp.PIPE,stderr=sp.PIPE,text=True,**as_worker)
        end=time.monotonic()+20
        while time.monotonic()<end:
            assert child.poll() is None,'worker finished before v7 capture boundary'
            work=list(store.glob('work-*'))
            if len(work)==1 and (work[0]/'reservations.rows').is_file() and (work[0]/'reservations.rows').stat().st_size>0 and (work[0]/'brand_profiles.rows').is_file():
                abandoned=work[0];break
            time.sleep(.025)
        assert abandoned is not None,'v7 actual capture boundary not reached'
        marker=private/'backup-worker-scratch.json';st=abandoned.stat()
        assert marker.stat().st_mode&0o077==0 and json.loads(marker.read_text())=={'format':1,'name':abandoned.name,'device':str(st.st_dev),'inode':str(st.st_ino),'owner':str(st.st_uid)}
        running=status();assert running['worker_status']=='running' and not running['worker_active']
        child.kill();child.wait(timeout=10);assert child.returncode==-9
        interrupted=status();assert interrupted['worker_status']=='interrupted' and not interrupted['worker_active'] and interrupted['automatic_export_available']
        assert {p.name:sha(p) for p in store.iterdir() if p.is_file()}==before and sha(private/'backup-vault.json')==vault
        check('SYS02 exact v7 populated capture interrupted after reservation rows, prior archive and receipt preserved',True)
    finally:
        if child is not None and child.poll() is None:child.kill();child.wait(timeout=10)
        if blocker.poll() is None:blocker.stdin.write('\n');blocker.stdin.flush()
        blocker.wait(timeout=10)
    assert blocker.returncode==0 and abandoned is not None
    run_worker();final=status();assert final['worker_active'] and final['worker_status']=='completed' and final['automatic_export_available']
    assert not abandoned.exists() and not (private/'backup-worker-scratch.json').exists() and not list(store.glob('work-*'))
    assert sha(private/'backup-vault.json')==vault and all(sha(store/n)==h for n,h in before.items())
    new=[p for p in store.glob('sokna-backup-*.skb.json') if p.name not in before];assert len(new)==1
    receipt_hash=sha(new[0]);receipt=json.loads(new[0].read_text());assert receipt['kind']=='automatic' and receipt['verified'] and receipt['schema']==schema and sha(store/receipt['name'])==receipt['sha256']
    password='Synthetic v7 automatic export 146!'
    status_code,raw,headers=request(host,path('maintenance/backup'),{'csrf':auth['X-CSRF-Token'],'username':cfg['admin_user'],'password':cfg['admin_password'],'backup_password':password,'mode':'automatic'},extra={'Cookie':auth['Cookie']})
    assert status_code==200 and raw.startswith(b'SOKNA-SKB1\n') and hashlib.sha256(raw).hexdigest()==headers['X-Backup-SHA256']
    # Rewrap/export must not alter the newly verified encrypted source. Inspect
    # the complete authenticated archive with the actual installed validator.
    with tempfile.TemporaryDirectory(prefix='v7-worker-verify-') as name:
        d=Path(name);sealed=d/'export.skb';plain=d/'payload.zip';sealed.write_bytes(raw)
        script=r'require $argv[1]."/core/TransactionCore.php";require $argv[1]."/core/Installer.php";require $argv[1]."/core/BusinessSnapshot.php";$schema=file_get_contents($argv[1]."/core/schema.sql");$cfg=json_decode(file_get_contents($argv[1]."/config.json"),true,32,JSON_THROW_ON_ERROR);\SoknaEvents\Recovery\maintenance_secure_backup_decrypt_file($argv[2],$argv[3],$argv[4]);$m=\SoknaEvents\Recovery\BusinessSnapshot::inspect($argv[3],$schema,$cfg["release"]);echo json_encode(["tables"=>count($m["tables"]),"profiles"=>$m["tables"]["contact_profiles"]["rows"],"links"=>$m["tables"]["contact_reservations"]["rows"],"reservations"=>$m["tables"]["reservations"]["rows"],"schema"=>$m["schema"]],JSON_THROW_ON_ERROR);'
        projection=json.loads(sp.check_output([*php,'-r',script,str(private),str(sealed),str(plain),password],env=env,timeout=60))
        assert projection['tables']==33 and projection['schema']==schema and projection['profiles']>=2 and projection['links']>=3 and projection['reservations']>=3
    assert sha(store/receipt['name'])==receipt['sha256'] and sha(new[0])==receipt_hash
    check('SYS02 exact v7 retry creates verified automatic snapshot and authenticated export with all 33 tables and populated CRM',True)
    # Restore the exact same authenticated automatic export, not a fresh/manual substitute.
    automatic_restore=restore_automatic(raw,password)
    assert automatic_restore['archive_sha256']==hashlib.sha256(raw).hexdigest()
    assert sha(store/receipt['name'])==receipt['sha256'] and sha(new[0])==receipt_hash
    return {'schema':schema,'tables':33,'interrupted':True,'previous_preserved':True,'tracked_scratch_removed':True,'automatic_receipt_sha256':receipt['sha256'],'portable_sha256':hashlib.sha256(raw).hexdigest(),'projection':projection,'automatic_restore':automatic_restore,'production_authorized':False}

def exercise_crm_zip(package,inventory,targets,request,fields,tablecount,root,check,port,evidence=None,php=None,env=None):
    assert os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('SOKNA_DISPOSABLE_DB')=='YES'
    sha=lambda b:hashlib.sha256(b).hexdigest()
    inv=json.loads(Path(inventory).read_text());assert inv['schema_profile']=='allocation-crm-v7' and inv['source_commit']==os.environ['GITHUB_SHA']
    src,dest,automatic_dest=targets
    assert (src[3],dest[3],automatic_dest[3])==('sz_crm_clean','sz_crm_restore','sz_crm_auto_restore')
    assert len({root(t[2]).resolve() for t in targets})==3
    receipt=exercise(package,inventory,[src],request,fields,tablecount,root,check,port=port)
    def client(target,user=None,password=None):
        host,prefix,web,db,mode=target;cfg=fields(db)
        path=lambda op:prefix+'/api.php?route='+urllib.parse.quote(op,safe='')
        st,raw,h=request(host,path('session'));assert st==200
        auth={'Cookie':h['Set-Cookie'].split(';')[0],'X-CSRF-Token':json.loads(raw)['csrf']}
        st,raw,h=request(host,path('login'),extra=auth,jsonbody={'username':user or cfg['admin_user'],'password':password or cfg['admin_password']});assert st==200 and json.loads(raw)['authenticated']
        auth={'Cookie':h.get('Set-Cookie',auth['Cookie']).split(';')[0],'X-CSRF-Token':json.loads(raw)['csrf']}
        def raw_api(op,body=None,status=200):
            st,raw,_=request(host,path(op),extra=auth,jsonbody=body);assert st==status,(op,st,status,raw[:200]);return json.loads(raw)
        seen=set()
        def api(op,body=None,status=200):
            if op not in ('registration/contact-save','registration/contact-link') or status in (400,403):return raw_api(op,body,status)
            if body['key'] in seen:return raw_api(op,body,status)
            scope=op.split('/')[-1];begin=raw_api('registration/contact-begin',{'scope':scope,'command':body});assert begin['pending']['key']==body['key']
            result=raw_api(op,body,status)
            out=raw_api('registration/contact-resolve',{'key':body['key'],'fence':status!=200});assert out['state']==('committed' if status==200 else 'fenced')
            if status==200:assert out['receipt']==result;seen.add(body['key'])
            return result
        api.raw=raw_api
        return cfg,api,auth,path
    cfg,api,auth,path=client(src)
    assert sha((root(src[2])/'core/schema.sql').read_bytes())==inv['schema_sha256']
    phone='+989120000000';events=[];reservations=[]
    start=datetime.now(ZoneInfo('Asia/Tehran'))+timedelta(days=2)
    for i in range(3):
        e=str(uuid.uuid4());events.append(e)
        api('manage/save',{'id':e,'version':0,'title':'رویداد مخاطب '+str(i),'venue':'نمونه','starts_at':start.strftime('%Y-%m-%dT%H:%M'),'ends_at':(start+timedelta(hours=2)).strftime('%Y-%m-%dT%H:%M'),'capacity':5,'slug':'crm-fixture-'+str(i),'summary':'داده مصنوعی','price_irr':'650000'})
        for v,act in enumerate(('schedule','open','publish'),1):api('manage/action',{'id':e,'version':v,'action':act})
        typ=api('registration/catalog',{'event':e})['types'][0]['id']
        r=api('hold',{'event':e,'type':typ,'first':'نام تاریخی '+str(i),'last':'آزمایشی','phone':phone,'source':'in_person','quantity':1,'key':uuid.uuid4().hex})['reservation_id'];reservations.append(r)
        api('confirm',{'event':e,'reservation':r,'amount_irr':'650000','method':'cash','reference':None,'key':uuid.uuid4().hex})
    def history(call):
        return [{'ticket':call('ticket/retrieve',{'event':e,'reservation':r}),'finance':call('report/summary',{'event':e})['finance']} for e,r in zip(events,reservations)]
    before=history(api)
    a,b,c=events;ra,rb,rc=reservations
    ids=[str(uuid.uuid4()),str(uuid.uuid4())]
    save=lambda e,i,v,n:{'event':e,'contact':i,'version':v,'first':n,'last':'مخاطب آزمایشی','phone':phone,'key':uuid.uuid4().hex}
    query={'event':a,'phone':phone,'after':None}
    assert api('registration/contact-profiles',query)['profiles']==[]
    d=save(a,ids[0],0,'شخص اول');assert api('registration/contact-save',d)==api('registration/contact-save',d)=={'id':ids[0],'version':1}
    api('registration/contact-save',save(c,ids[1],0,'شخص دوم'))
    assert {x['id'] for x in api('registration/contact-profiles',query)['profiles']}==set(ids)
    detail=lambda e,i:{'event':e,'contact':i,'after':None}
    assert api('registration/contact-detail',detail(a,ids[0]))['rows']==[]
    assert api('registration/contact-detail',detail(c,ids[1]))['rows']==[]
    check('CRM independent identities with shared mobile and no implicit reservation linkage',True)
    edit=save(a,ids[0],1,'نام اصلاح شده');assert api('registration/contact-save',edit)=={'id':ids[0],'version':2}
    api('registration/contact-save',save(a,ids[0],1,'ویرایش کهنه'),409)
    def link(e,r,i,previous=None):
        return {'event':e,'reservation':r,'contact':i,'previous':previous,'confirmed':True,'key':uuid.uuid4().hex}
    l=link(a,ra,ids[0]);api('registration/contact-link',l|{'confirmed':False},400)
    api('registration/contact-link',link(a,rc,ids[0]),403)
    assert api('registration/contact-link',l)==api('registration/contact-link',l)=={'reservation':ra,'contact':ids[0]}
    api('registration/contact-link',link(b,rb,ids[0]));api('registration/contact-link',link(c,rc,ids[1]))
    api('registration/contact-link',link(a,ra,ids[1]),409)
    api('registration/contact-link',link(b,rb,None,ids[0]))
    assert api('registration/contact-link-state',{'event':b,'reservation':rb})['contact'] is None
    api('registration/contact-link',link(b,rb,ids[0]))
    assert {x['id'] for x in api('registration/contact-detail',detail(a,ids[0]))['rows']}=={ra,rb}
    assert history(api)==before
    check('CRM explicit link/unlink, replay, stale revision, and historical ticket and finance invariants',True)
    roles={r['name']:r['id'] for r in api('iam/list',{})['roles']}
    username='crm-fixture-staff';password='Synthetic CRM staff 1405!'
    api('iam/create',{'manager_username':cfg['admin_user'],'manager_password':cfg['admin_password'],'username':username,'password':password,'role':roles['stage-registration'],'events':[a]})
    _,staff,_,_=client(src,username,password)
    scoped=staff('registration/contact-profiles',query);assert scoped['can_create'] is False and [x['id'] for x in scoped['profiles']]==[ids[0]]
    visible=staff('registration/contact-detail',detail(a,ids[0]));assert visible['profile']['editable'] is False and [x['id'] for x in visible['rows']]==[ra]
    staff('registration/contact-detail',detail(a,ids[1]),403);staff('registration/contact-detail',detail(c,ids[1]),403)
    staff('registration/contact-save',save(a,ids[0],2,'نام غیرمجاز'),403);staff('registration/contact-link',link(a,ra,None,ids[0]),403)
    check('CRM limited registration role reads only authorized identities and linked event history; mutations denied',True)
    raw=api.raw;unknown=save(a,str(uuid.uuid4()),0,'نام درخواست نامطمئن')
    raw('registration/contact-save',unknown,409)
    assert raw('registration/contact-begin',{'scope':'contact-save','command':unknown})['pending']['key']==unknown['key']
    pending=raw('registration/contact-pending',{});assert pending['outcome']=={'state':'unknown'} and pending['pending']['contact']==unknown['contact'] and 'first' not in pending['pending'] and 'phone' not in pending['pending'] and 'digest' not in pending['pending']
    assert staff('registration/contact-pending',{})['pending'] is None
    staff('registration/contact-begin',{'scope':'contact-save','command':unknown},403)
    staff('registration/contact-resolve',{'key':unknown['key'],'fence':True},409)
    raw('registration/contact-save',unknown|{'first':'درخواست متفاوت'},409)
    other=save(b,str(uuid.uuid4()),0,'درخواست دوم');raw('registration/contact-begin',{'scope':'contact-save','command':other},409)
    assert raw('registration/contact-resolve',{'key':unknown['key'],'fence':False})=={'state':'unknown'} and raw('registration/contact-pending',{})['pending']['key']==unknown['key']
    assert raw('registration/contact-resolve',{'key':unknown['key'],'fence':True})=={'state':'fenced'}
    raw('registration/contact-save',unknown,409);assert raw('registration/contact-pending',{})['pending'] is None
    check('CRM durable actor-scoped intent: no unregistered mutation, no changed body, unknown not released, exact fence rejects late write',True)
    visual,dense_report=exercise_crm_browser(src,port,cfg,events,reservations,ids,phone,api,check,evidence,roles,client) if evidence is not None else ([],[])
    assert history(api)==before
    projection=[api('registration/contact-detail',detail(a,ids[0])),api('registration/contact-detail',detail(c,ids[1]))]
    bp='Synthetic CRM ZIP restore 1405!'
    st,backup,h=request(src[0],path('maintenance/backup'),{'csrf':auth['X-CSRF-Token'],'username':cfg['admin_user'],'password':cfg['admin_password'],'backup_password':bp,'mode':'fresh'},extra={'Cookie':auth['Cookie']})
    assert st==200 and backup.startswith(b'SOKNA-SKB1\n') and sha(backup)==h['X-Backup-SHA256']
    assert restore_exercise(dest,request,fields,tablecount,root,check,backup,bp,expected_tables=33)
    _,restored,_,_=client(dest)
    assert projection==[restored('registration/contact-detail',detail(a,ids[0])),restored('registration/contact-detail',detail(c,ids[1]))] and history(restored)==before
    assert sha((root(dest[2])/'core/schema.sql').read_bytes())==inv['schema_sha256']
    check('CRM independent encrypted restore preserves identity, explicit relationships, ticket and ledger',True)
    worker=None
    if php is not None and env is not None:
        def restore_automatic(archive,password):
            assert tablecount(automatic_dest[3])==0 and not root(automatic_dest[2]).exists()
            expected_sha=sha(archive)
            assert restore_exercise(automatic_dest,request,fields,tablecount,root,check,archive,password,expected_tables=33)
            _,automatic_readback,_,_=client(automatic_dest)
            assert tablecount(automatic_dest[3])==33
            assert sha((root(automatic_dest[2])/'core/schema.sql').read_bytes())==inv['schema_sha256']
            assert projection==[automatic_readback('registration/contact-detail',detail(a,ids[0])),automatic_readback('registration/contact-detail',detail(c,ids[1]))]
            assert history(automatic_readback)==before and history(api)==before
            assert projection==[api('registration/contact-detail',detail(a,ids[0])),api('registration/contact-detail',detail(c,ids[1]))]
            assert sha(archive)==expected_sha
            check('SYS02 same automatic v7 export restored in independent empty database; exact CRM relationships, tickets and ledger readback',True)
            return {'archive_sha256':expected_sha,'schema':inv['schema_sha256'],'tables':33,'destination':automatic_dest[3],'restored':True,'crm_equal':True,'ticket_ledger_equal':True,'source_unchanged':True}
        worker=exercise_worker_v7(root(src[2]),php,env,api,events,request,src[0],path,auth,cfg,check,restore_automatic)
        assert history(api)==before and projection==[api('registration/contact-detail',detail(a,ids[0])),api('registration/contact-detail',detail(c,ids[1]))]
    return receipt|{'schema_sha256':inv['schema_sha256'],'independent_identity':True,'explicit_links':True,'acl':True,'historical_unchanged':True,'restored':True,'backup_sha256':sha(backup),'browser_visual':visual,'dense_report':dense_report,'worker_v7':worker}


def exercise_crm_migration(src,dest,clean,event,res,projection,client,share,before,inventory,request,fields,tablecount,root,check,php,env,repo,point_targets,port=None,evidence=None):
    """Actual signed v6 -> v7 routine update, with both recovery points and exact fresh catalog."""
    import re,shutil,subprocess,tempfile
    assert os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('SOKNA_DISPOSABLE_DB')=='YES'
    assert (src[3],dest[3],clean[3])==('sz_media_zip_clean','sz_crm_upgrade_restore','sz_crm_clean')
    sha=lambda b:hashlib.sha256(b).hexdigest()
    commit=os.environ['GITHUB_SHA'];assert re.fullmatch('[a-f0-9]{40}',commit)
    private=Path(root(src[2])).resolve();state=json.loads((private/'release-state.json').read_text())
    webroot=Path(src[2]);web_before={x.relative_to(webroot).as_posix():hashlib.sha256(x.read_bytes()).hexdigest() for x in webroot.rglob('*') if x.is_file() and not x.is_symlink()}
    assert state['phase']=='ready' and state['current']=='baseline' and tablecount(src[3])==31
    schema=(private/'core/schema.sql').read_bytes();assert sha(schema)==state['schema']
    raw_ddl=(repo/'shared-host/phase1/contact-profiles-migration.sql').read_bytes()
    target_schema=schema+raw_ddl;target_hash=sha(target_schema)
    inv=json.loads(Path(inventory).read_text());assert inv['source_commit']==commit and inv['schema_profile']=='allocation-crm-v7' and inv['schema_sha256']==target_hash
    assert (root(clean[2])/'core/schema.sql').read_bytes()==target_schema and tablecount(clean[3])==33
    ddl=[x.strip() for x in '\n'.join(line for line in raw_ddl.decode().splitlines() if not line.startswith('--')).split(';') if x.strip()]
    assert len(ddl)==2 and ddl[0].startswith('CREATE TABLE contact_profiles (') and ddl[1].startswith('CREATE TABLE contact_reservations (')
    cfg,api,auth,path=client(src);assert projection(src,api,auth,path)==before
    body={'event':event,'reservation':res};assert api('ticket/link',body)==share
    assert cfg['db_host']=='127.0.0.1' and cfg['db_user']=='sz_qa'
    php_plan=r'''require $argv[1].'/core/TransactionCore.php';require $argv[1].'/core/Installer.php';require $argv[1].'/control/MigrationJournal.php';
$d=json_decode(stream_get_contents(STDIN),true,16,JSON_THROW_ON_ERROR);$s=file_get_contents($argv[1].'/core/schema.sql');$cfg=$d['cfg'];
if(PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||getenv('SOKNA_DISPOSABLE_DB')!=='YES'||$cfg['db_name']!=='sz_media_zip_clean'||$cfg['db_host']!=='127.0.0.1'||$cfg['db_user']!=='sz_qa')throw new RuntimeException('fixture only');
$p=\SoknaEvents\Install\Installer::connectSchema($cfg,$s,hash('sha256',$s));
$cfg['db_name']='sz_crm_migration_plan';$q=\SoknaEvents\Install\Installer::connectSchema($cfg,$s,hash('sha256',$s));
if((int)$q->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn()!==0)throw new RuntimeException('fixture scratch not empty');
$engine=stripos($q->query('SELECT VERSION()')->fetchColumn(),'MariaDB')!==false?'mariadb':'mysql';
$method=new ReflectionMethod(\SoknaEvents\Install\Installer::class,'statements');
foreach($method->invoke(null,$s,$engine) as $sql)$q->exec($sql);
$fp=\SoknaEvents\Update\MigrationJournal::fingerprint($p);if($fp!==\SoknaEvents\Update\MigrationJournal::fingerprint($q))throw new RuntimeException('scratch fingerprint mismatch');
$steps=[];foreach($d['ddl'] as $sql){$q->exec($sql);$next=\SoknaEvents\Update\MigrationJournal::fingerprint($q);$steps[]=['sql'=>$sql,'before'=>$fp,'after'=>$next];$fp=$next;}
$cfg['db_name']='sz_crm_clean';$target=file_get_contents($argv[2]);$fresh=\SoknaEvents\Install\Installer::connectSchema($cfg,$target,hash('sha256',$target));
if($fp!==\SoknaEvents\Update\MigrationJournal::fingerprint($fresh))throw new RuntimeException('fresh destination fingerprint mismatch');
echo json_encode(['engine'=>$engine,'steps'=>$steps,'fingerprint'=>$fp],JSON_THROW_ON_ERROR);'''
    payload={'cfg':{k:str(cfg[k]) for k in ('db_host','db_port','db_name','db_user','db_password')},'ddl':ddl}
    fresh_schema=root(clean[2])/'core/schema.sql'
    plan_data=json.loads(subprocess.check_output([*php,'-r',php_plan,str(private),str(fresh_schema)],input=json.dumps(payload).encode(),env=env,timeout=60))
    check('CRM real scratch DDL fingerprint equals independently installed exact v7',True)
    plan={'format':'sokna-events-contact-profiles-migration-v7','product':'sokna-events','from':state['schema'],'to':target_hash,'steps':plan_data['steps']}
    target='qa-crm-v7-migrated';seq=state['high_water']+1
    with tempfile.TemporaryDirectory(prefix='crm-v7-migration-') as name:
        d=Path(name);d.chmod(0o700)
        for k in ('core','ui','engine'):shutil.copytree(private/k,d/k)
        (d/'core/schema.sql').write_bytes(target_schema);(d/'plan.json').write_text(json.dumps(plan,separators=(',',':')))
        key=d/'key';key.write_bytes(subprocess.check_output([*php,'-r',"$k=sodium_crypto_sign_seed_keypair(hash('sha256','sokna-zip-disposable-fixture-v1:'.$argv[1],true));echo sodium_crypto_sign_secretkey($k);",commit],env=env));key.chmod(0o600)
        archive=d/'update.zip';subprocess.run([*php,str(repo/'shared-host/update/build-code.php'),str(d/'core'),state['current'],target,str(seq),str(key),str(archive),str(d/'plan.json')],env=env|{'SOKNA_COMPONENT_ROOT':str(d)},check=True,capture_output=True,timeout=40)
        raw=archive.read_bytes();archive_hash=sha(raw)
        host,prefix=src[:2];route=prefix+'/routine-update.php'
        def call(action=None,body=None,upload=False,expected=200):
            st,b,_=request(host,route if action else route+'?status=1',{'action':action,**(body or {})} if action else None,extra=auth,files={'archive':('migration.zip',raw)} if upload else None);assert st==expected,(action,st,b[:400]);return json.loads(b).get('routine')
        legacy_control=exercise_prior_crm_control(private,raw,src,request,tablecount,check,php,env,repo,d,key,state,port,evidence)
        web_expected=web_before|{'emergency-v2.php':legacy_control['bridge']['gateway_sha256']}
        assert {x.relative_to(webroot).as_posix():hashlib.sha256(x.read_bytes()).hexdigest() for x in webroot.rglob('*') if x.is_file() and not x.is_symlink()}==web_expected
        p=call('inspect',upload=True)['preview'];assert p['mode']=='migration' and p['migration']['steps']==2 and p['archive_sha256']==archive_hash
        s=call('start',{'confirmed':'yes','archive_sha256':archive_hash,'release':p['release']},True);job=s['job']['id'];assert s['state']=='staged' and s['application_available'] and tablecount(src[3])==31
        s=call('next',{'job':job,'phase':s['phase']});assert s['phase']=='migration-0' and not s['application_available'] and not s['can_cancel'] and tablecount(src[3])==31
        j=json.loads((private/'migration-journal.json').read_text());pin=j['recovery']
        def verified(point,schema_hash):
            p=private/'backups'/point['name'];side=json.loads(Path(str(p)+'.json').read_text())
            assert side['schema']==schema_hash and side['verified'] is True and sha(p.read_bytes())==point['sha256']==side['sha256']
            return point['sha256']
        pre=verified(pin,state['schema'])
        s=call('next',{'job':job,'phase':s['phase']});assert s['phase']=='migration-1' and s['migration_done']==1 and tablecount(src[3])==32
        call('next',{'job':job,'phase':'migration-0'},expected=409)
        s=call('next',{'job':job,'phase':s['phase']});assert s['phase']=='migration-publish' and not s['application_available'] and s['migration_done']==2 and tablecount(src[3])==33
        s=call('next',{'job':job,'phase':s['phase']});assert s['state']=='complete' and s['application_available']
        assert verified(pin,state['schema'])==pre
        post=[json.loads(p.read_text()) for p in (private/'backups').glob('sokna-recovery-*.skb.json')]
        post=[x for x in post if x['schema']==target_hash];assert len(post)==1
        post_hash=verified(post[0],target_hash)
        final=json.loads((private/'release-state.json').read_text());assert final['current']==target and final['schema']==target_hash
        assert {x.relative_to(webroot).as_posix():hashlib.sha256(x.read_bytes()).hexdigest() for x in webroot.rglob('*') if x.is_file() and not x.is_symlink()}==web_expected
        check('CRM signed routine update verifies source and target recovery points; stale checkpoint rejected; installed webroot byte-for-byte unchanged',True)
    cfg,api,auth,path=client(src)
    post_pin=json.loads((private/'post-migration-recovery.json').read_text());assert post_pin=={'format':1,'schema':target_hash,'recovery':{'name':post[0]['name'],'sha256':post_hash}}
    status=api('maintenance/status',{});assert status['post_migration_export_available'] is True and status['post_migration_created_at']==post[0]['created_at']
    bp='Synthetic CRM exact point portable 1405!'
    form={'csrf':auth['X-CSRF-Token'],'username':cfg['admin_user'],'password':cfg['admin_password'],'backup_password':bp,'mode':'post-migration'}
    st,_,_=request(src[0],path('maintenance/backup'),form);assert st==401
    st,_,_=request(src[0],path('maintenance/backup'),form|{'csrf':'0'*64},extra={'Cookie':auth['Cookie']});assert st==403
    st,export,headers=request(src[0],path('maintenance/backup'),form,extra={'Cookie':auth['Cookie']});assert st==200 and export.startswith(b'SOKNA-SKB1\n') and sha(export)==headers['X-Backup-SHA256'] and headers['X-Backup-Source-SHA256']==post_hash and headers['X-Backup-Schema']==target_hash and headers['X-Backup-Kind']=='post-migration' and int(headers['X-Backup-Created-At'])==post[0]['created_at']
    assert verified(post[0],target_hash)==post_hash and verified(pin,state['schema'])==pre
    check('CRM authorized manager HTTP export of exact post-migration point; anonymous and bad CSRF denied, source bytes preserved',True)
    points=[(pin,pre,state['schema'],31),(post[0],post_hash,target_hash,33)]
    emergency_exports,emergency_receipt=exercise_emergency_points(private,src,points,export,bp,request,check,php,env,port,evidence)
    point_receipts=restore_exact_crm_points(points,point_targets,projection,client,share,before,body,request,fields,tablecount,root,check,emergency_exports,bp)
    assert projection(src,api,auth,path)==before and api('ticket/link',body)==share
    phone='+989120000001';contact=str(uuid.uuid4());query={'event':event,'phone':phone,'after':None}
    assert api('registration/contact-profiles',query)['profiles']==[]
    new={'event':event,'contact':contact,'version':0,'first':'مخاطب','last':'پس از ارتقا','phone':phone,'key':uuid.uuid4().hex}
    def committed(op,command):
        scope=op.split('/')[-1];assert api('registration/contact-begin',{'scope':scope,'command':command})['pending']['key']==command['key']
        r=api(op,command);assert api('registration/contact-resolve',{'key':command['key'],'fence':False})=={'state':'committed','receipt':r};return r
    assert committed('registration/contact-save',new)==api('registration/contact-save',new)=={'id':contact,'version':1}
    link={'event':event,'reservation':res,'contact':contact,'previous':None,'confirmed':True,'key':uuid.uuid4().hex}
    assert committed('registration/contact-link',link)=={'reservation':res,'contact':contact}
    detail={'event':event,'contact':contact,'after':None};record=api('registration/contact-detail',detail)
    assert {x['id'] for x in record['rows']}=={res}
    assert projection(src,api,auth,path)==before and api('ticket/link',body)==share
    bp='Synthetic CRM migrated restore 1405!'
    st,backup,h=request(src[0],path('maintenance/backup'),{'csrf':auth['X-CSRF-Token'],'username':cfg['admin_user'],'password':cfg['admin_password'],'backup_password':bp,'mode':'fresh'},extra={'Cookie':auth['Cookie']})
    assert st==200 and backup.startswith(b'SOKNA-SKB1\n') and sha(backup)==h['X-Backup-SHA256']
    assert restore_exercise(dest,request,fields,tablecount,root,check,backup,bp,expected_tables=33)
    _,ra,rt,rp=client(dest)
    assert projection(dest,ra,rt,rp)==before and ra('ticket/link',body)==share and ra('registration/contact-detail',detail)==record
    assert sha((root(dest[2])/'core/schema.sql').read_bytes())==target_hash
    check('CRM migrated installation preserves historical ticket, finance, media, template and explicit CRM identity through independent encrypted restore',True)
    return {'source_schema':state['schema'],'target_schema':target_hash,'engine':plan_data['engine'],'fingerprint':plan_data['fingerprint'],'archive_sha256':archive_hash,'pre_recovery_sha256':pre,'post_recovery_sha256':post_hash,'point_restores':point_receipts,'post_export_sha256':sha(export),'post_export_authorized':True,'emergency_export':emergency_receipt,'webroot_unchanged':True,'prior_control':legacy_control,'restored_backup_sha256':sha(backup),'schema_tables':33,'historical_unchanged':True,'restored':True,'production_authorized':False}




def exercise_prior_crm_control(private,app_zip,src,request,tablecount,check,php,env,repo,work,key,app_state,port=None,evidence=None):
    """Exact historical control code selected through signed V2, no manual file replacement.
    The existing v6 source is unchanged; only the selected control differs.
    """
    import html,re,subprocess
    assert os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('SOKNA_DISPOSABLE_DB')=='YES' and src[3]=='sz_media_zip_clean'
    old_sha='1666633f25a7ccab12d541380356a7c5252b0283'
    source=Path(os.environ['SOKNA_QA_PRIOR_CONTROL']).resolve()
    old_manifest=json.loads((source/'identity.json').read_text())
    names=('Dispatch.php','FixedGate.php','MigrationJournal.php','Slots.php')
    sha=lambda b:hashlib.sha256(b).hexdigest()
    assert old_manifest['source_commit']==old_sha and set(old_manifest['files'])==set(names)
    assert all(sha((source/n).read_bytes())==old_manifest['files'][n] for n in names)
    assert b'sokna-events-contact-profiles-migration-v7' not in (source/'MigrationJournal.php').read_bytes()
    assert b'sokna-events-contact-profiles-migration-v7' in (private/'control/MigrationJournal.php').read_bytes()
    recovery=sha(('sokna-events-disposable-ci-v1:recovery:'+os.environ['GITHUB_SHA']).encode())
    assert json.loads((private/'update-recovery.json').read_text())['sha256']==sha(recovery.encode())
    host,prefix=src[:2]
    def call(action,archive=None,expected=200):
        st,b,_=request(host,prefix+'/update.php',{'action':action,'recovery_key':recovery},files={'archive':('signed.zip',archive)} if archive is not None else None)
        assert st==expected,(action,st)
        if expected!=200:
            assert b'id="error"' in b
            return None
        m=re.search(rb'<section id="result"[^>]*data-state="([^"]+)"',b);assert m,action
        return json.loads(html.unescape(m[1].decode()))
    initial=call('control-status')
    immutable={n:sha((private/n).read_bytes()) for n in ('release-trust.pub','control-baseline.json','control/ControlAnchor.php','control/EmergencyExport.php','rescue-manifest.json')}
    app_before=(private/'release-state.json').read_bytes()
    def signed(directory,state,label):
        out=work/(label+'.zip')
        r=json.loads(subprocess.check_output([*php,str(repo/'shared-host/update/build-control.php'),str(directory),state['control_active'],str(state['control_high_water']+1),state['control_installation'],app_state['schema'],app_state['current'],str(key),str(out)],env=env,timeout=40))
        raw=out.read_bytes();assert sha(raw)==r['archive_sha256']
        assert call('control-stage',raw)['control_phase']=='staged'
        prepared=call('control-prepare');assert prepared['control_phase']=='prepared' and prepared['control_recovery_recorded']
        ready=call('control-probe');assert ready['control_phase']=='ready' and ready['control_active']==r['control_digest'] and ready['control_files_verified']
        assert (private/'release-state.json').read_bytes()==app_before and tablecount(src[3])==31
        return ready,r
    old,old_receipt=signed(source,initial,'historical-control')
    # The migration package has the correct trust signature, but the prior policy
    # does not recognize this schema/plan. Reject without touching app state.
    call('stage',app_zip,expected=400)
    assert (private/'release-state.json').read_bytes()==app_before and tablecount(src[3])==31 and not (private/'migration-journal.json').exists()
    assert call('control-status')['control_active']==old['control_active']
    new,new_receipt=signed(private/'control',old,'crm-control')
    # Explicit add-only action on exact HTTP entry, not an implicit probe or
    # status side effect. Historical fixed files remain untouched.
    gateway=Path(src[2])/'emergency-v2.php';assert not gateway.exists() and not gateway.is_symlink()
    gateway.write_bytes(b'disposable collision sentinel');gateway.chmod(0o644)
    call('rescue-gateway-install',expected=400);assert gateway.read_bytes()==b'disposable collision sentinel';gateway.unlink()
    bridge_visual=[]
    if evidence is not None:
        from playwright.sync_api import sync_playwright,expect
        assert port and isinstance(port,int)
        evidence.mkdir(parents=True,exist_ok=True)
        with sync_playwright() as pw:
            options={'headless':True,'args':['--no-sandbox','--no-proxy-server','--host-resolver-rules=MAP *.qa.invalid 127.0.0.1, EXCLUDE localhost']}
            if os.getenv('SOKNA_CHROMIUM'):options['executable_path']=os.environ['SOKNA_CHROMIUM']
            browser=pw.chromium.launch(**options);ctx=browser.new_context(ignore_https_errors=True,viewport={'width':390,'height':900})
            try:
                page=ctx.new_page();page.goto(f'https://{host}:{port}{prefix}/routine-update.php')
                if not page.locator('#emergency').evaluate('e=>e.open'):page.locator('#emergency > summary').click()
                page.locator('#historical-bridge > summary').click()
                expect(page.locator('#bridge-install')).to_be_enabled(timeout=25000)
                page.locator('#bridge-key').fill(recovery)
                with page.expect_response(lambda r:r.url.endswith('/update.php') and r.request.method=='POST') as response:
                    page.locator('#bridge-install').click()
                assert response.value.status==200
                m=re.search(r'<section id="result"[^>]*data-state="([^"]+)"',response.value.text());assert m
                installed=json.loads(html.unescape(m[1]))
                expect(page.locator('#bridge-message')).to_contain_text('مسیر مستقل مقصد تأیید شد')
                expect(page.locator('#bridge-key')).to_have_value('');expect(page.locator('#bridge-open')).to_be_focused()
                assert recovery not in page.evaluate('JSON.stringify([localStorage,sessionStorage])')
                assert page.evaluate('document.documentElement.scrollWidth <= innerWidth+1')
                f=evidence/'historical-bridge-install-390.png';page.screenshot(path=str(f),animations='disabled');bridge_visual.append({'name':f.name,'sha256':sha(f.read_bytes())})
                page.locator('#bridge-open').click();expect(page.locator('input[name=recovery_key]')).to_be_visible()
                check('CRM signed routine page explicitly installs historical destination gateway with exact receipt and cleared key',True)
            finally:ctx.close();browser.close()
    else:installed=call('rescue-gateway-install')
    assert installed['rescue_gateway_installed'] is True
    gh=sha(gateway.read_bytes());assert installed['rescue_gateway_sha256']==gh and gateway.stat().st_mode&0o022==0
    inode=gateway.stat().st_ino
    assert call('rescue-gateway-install')['rescue_gateway_sha256']==gh and gateway.stat().st_ino==inode
    st,gateway_html,_=request(host,prefix+'/emergency-v2.php');assert st==200 and b'name="recovery_key"' in gateway_html
    # Real compatible rollback and re-upgrade, with monotonic high-water.
    high=new['control_high_water'];back=call('control-rollback');assert back['control_active']==old['control_active'] and back['control_high_water']==high
    st,gateway_html,_=request(host,prefix+'/emergency-v2.php');assert st==503 and b'name="recovery_key"' not in gateway_html and sha(gateway.read_bytes())==gh
    new,new_receipt=signed(private/'control',back,'crm-control-after-rollback');assert new['control_high_water']==high+1
    assert call('rescue-gateway-install')['rescue_gateway_sha256']==gh and gateway.stat().st_ino==inode
    st,gateway_html,_=request(host,prefix+'/emergency-v2.php');assert st==200 and b'name="recovery_key"' in gateway_html
    check('CRM actual signed historical control upgrade adds exact gateway without overwrite; compatible rollback disables ABI and signed retry preserves gateway and high-water',True)
    assert all(sha((private/n).read_bytes())==h for n,h in immutable.items())
    check('CRM historical control exact bytes reject new signed plan; signed Control V2 upgrade preserves v6 source and immutable trust',True)
    return {'historical_source_commit':old_sha,'historical_files':old_manifest['files'],'old_control_digest':old['control_active'],'new_control_digest':new['control_active'],'old_archive_sha256':old_receipt['archive_sha256'],'new_archive_sha256':new_receipt['archive_sha256'],'old_rejected_without_ddl':True,'signed_upgrade':True,'immutable_preserved':True,'bridge':{'gateway_sha256':gh,'collision_rejected':True,'retry_same_inode':True,'rollback_disables_abi':True,'signed_reupgrade':True,'high_water_preserved':True,'browser_visual':bridge_visual,'production_authorized':False}}


def exercise_emergency_points(private,src,points,manager_export,bp,request,check,php,env,port,evidence):
    """Exact source/destination migration points through the fixed independent web route.
    Only a disposable source core is intentionally damaged and then restored byte-for-byte.
    No fixed anchor update, no real customer data, no actual provider calls.
    """
    import subprocess,tempfile,re
    assert os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('SOKNA_DISPOSABLE_DB')=='YES' and src[3]=='sz_media_zip_clean'
    sha=lambda b:hashlib.sha256(b).hexdigest()
    host,prefix=src[:2];route=prefix+'/emergency.php'
    recovery=sha(('sokna-events-disposable-ci-v1:recovery:'+os.environ['GITHUB_SHA']).encode())
    assert json.loads((private/'update-recovery.json').read_text())['sha256']==sha(recovery.encode())
    state=json.loads((private/'release-state.json').read_text());assert state['phase']=='ready' and state['current']=='qa-crm-v7-migrated' and not (private/'migration-journal.json').exists()
    core=private/'releases'/state['current']/'core/TransactionCore.php';original=core.read_bytes()
    pointer=private/'post-migration-recovery.json';pointer_bytes=pointer.read_bytes()
    protected={str(x):sha(x.read_bytes()) for x in [pointer,private/'release-state.json',private/'config.json',private/'control-baseline.json',private/'control/EmergencyExport.php',private/'rescue-manifest.json',*(private/'backups'/p[0]['name'] for p in points)]}
    exports={};visual=[];browser_digest=None
    def form(mode,key=recovery,password=bp):return {'mode':mode,'recovery_key':key,'backup_password':password}
    def plaintext_sha(raw):
        with tempfile.TemporaryDirectory(prefix='qa140-rescue-compare-') as name:
            d=Path(name);d.chmod(0o700);f=d/'export.skb';f.write_bytes(raw);f.chmod(0o600)
            code=r'''require $argv[1].'/rescue/Maintenance.php';\SoknaEvents\Recovery\maintenance_secure_backup_decrypt_file($argv[2],$argv[3],$argv[4]);echo hash_file('sha256',$argv[3]);'''
            return subprocess.check_output([*php,'-r',code,str(private),str(f),str(d/'plain.zip'),bp],env=env,text=True,timeout=60).strip()
    try:
        core.write_bytes(original+b'\n/* disposable exact QA fault */\n')
        st,_,_=request(host,prefix+'/api.php?route=session');assert st==503
        st,body,_=request(host,route);assert st==200 and b'value="post-migration"' in body and recovery.encode() not in body and bp.encode() not in body
        for mode,point in zip(('pinned','post-migration'),points):
            st,raw,h=request(host,route,form(mode));assert st==200 and raw.startswith(b'SOKNA-SKB1\n')
            assert h['X-Backup-Source-SHA256']==point[1] and h['X-Backup-Schema']==point[2] and h['X-Backup-Kind']==mode and h['X-Backup-SHA256']==sha(raw)
            exports[point[3]]=raw
        assert plaintext_sha(exports[33])==plaintext_sha(manager_export)
        # New gateway uses selected signed Dispatch and immutable rescue ABI.
        # It must produce the exact same authenticated plaintext, without core.
        bridge_route=prefix+'/emergency-v2.php'
        st,html,_=request(host,bridge_route);assert st==200 and b'name="recovery_key"' in html and recovery.encode() not in html
        bform={'recovery_key':recovery,'backup_password':bp}
        st,bridge,bh=request(host,bridge_route,bform);assert st==200 and bridge.startswith(b'SOKNA-SKB1\n')
        assert bh['X-Backup-Source-SHA256']==points[1][1] and bh['X-Backup-Schema']==points[1][2] and bh['X-Backup-Kind']=='post-migration' and bh['X-Backup-SHA256']==sha(bridge)
        assert plaintext_sha(bridge)==plaintext_sha(exports[33])==plaintext_sha(manager_export)
        st,rejected,_=request(host,bridge_route,bform|{'recovery_key':'0'*64});assert st==403 and not rejected.startswith(b'SOKNA-SKB1\n') and bp.encode() not in rejected
        try:
            pointer.write_text(json.dumps({'format':1,'schema':points[1][2],'recovery':{'name':points[0][0]['name'],'sha256':points[0][1]}}))
            st,rejected,_=request(host,bridge_route,bform);assert st in (400,503) and not rejected.startswith(b'SOKNA-SKB1\n') and bp.encode() not in rejected
        finally:pointer.write_bytes(pointer_bytes)
        old_destination_digest=sha(exports[33]);exports[33]=bridge
        check('CRM added gateway with damaged core returns exact destination only; wrong key and source substitution rejected; gateway bytes selected for independent restore',True)
        check('CRM independent emergency HTTP source and exact destination points with actual damaged active core; manager payload identical',True)
        st,raw,_=request(host,route,form('post-migration','0'*64));assert st==403 and not raw.startswith(b'SOKNA-SKB1\n') and recovery.encode() not in raw and bp.encode() not in raw
        try:
            # Even a valid source archive is not the selected destination point.
            pointer.write_text(json.dumps({'format':1,'schema':points[1][2],'recovery':{'name':points[0][0]['name'],'sha256':points[0][1]}}))
            st,raw,_=request(host,route,form('post-migration'));assert st==400 and not raw.startswith(b'SOKNA-SKB1\n') and bp.encode() not in raw
        finally:pointer.write_bytes(pointer_bytes)
        check('CRM emergency rejects wrong authority and source substitution without archive or secret reflection',True)
        if evidence is not None:
            from playwright.sync_api import sync_playwright,expect
            assert port and isinstance(port,int);evidence.mkdir(parents=True,exist_ok=True)
            with sync_playwright() as pw:
                options={'headless':True,'args':['--no-sandbox','--no-proxy-server','--host-resolver-rules=MAP *.qa.invalid 127.0.0.1, EXCLUDE localhost']}
                if os.getenv('SOKNA_CHROMIUM'):options['executable_path']=os.environ['SOKNA_CHROMIUM']
                browser=pw.chromium.launch(**options);ctx=browser.new_context(ignore_https_errors=True,accept_downloads=True,viewport={'width':390,'height':900})
                try:
                    page=ctx.new_page();url=f'https://{host}:{port}{route}'
                    def shot(name):
                        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth+1')
                        f=evidence/name;page.screenshot(path=str(f),animations='disabled');visual.append({'name':f.name,'sha256':sha(f.read_bytes())})
                    page.goto(url);selector=page.locator('select[name=mode]');expect(selector).to_be_visible();selector.select_option('post-migration')
                    expect(page.locator('#point-help')).to_contain_text('هیچ فایل جایگزین صادر نمی‌شود');shot('emergency-post-migration-390.png')
                    page.locator('input[name=recovery_key]').fill('1'*64);page.locator('input[name=backup_password]').fill(bp);page.get_by_role('button',name='دریافت فایل رمزنگاری‌شده').click()
                    expect(page.locator('#error')).to_contain_text('کلید مستقل نگهداری معتبر نیست');expect(selector).to_have_value('post-migration');expect(page.locator('input[name=recovery_key]')).to_have_value('');expect(page.locator('input[name=backup_password]')).to_have_value('')
                    shot('emergency-denied-390.png')
                    page.set_viewport_size({'width':1440,'height':900});page.goto(url);selector.select_option('post-migration');shot('emergency-post-migration-1440.png')
                    page.locator('input[name=recovery_key]').fill(recovery);page.locator('input[name=backup_password]').fill(bp)
                    with page.expect_download(timeout=60000) as downloaded:page.get_by_role('button',name='دریافت فایل رمزنگاری‌شده').click()
                    raw=Path(downloaded.value.path()).read_bytes();assert raw.startswith(b'SOKNA-SKB1\n') and plaintext_sha(raw)==plaintext_sha(exports[33]);browser_digest=sha(raw)
                    check('CRM actual independent emergency browser 390/1440, denial without secrets and exact destination download',True)
                finally:ctx.close();browser.close()
    finally:core.write_bytes(original)
    assert sha(core.read_bytes())==sha(original) and all(sha(Path(n).read_bytes())==h for n,h in protected.items())
    check('CRM emergency export source core restored exactly, pointers and encrypted source archives unchanged',True)
    return exports,{'source_sha256':points[0][1],'destination_sha256':points[1][1],'source_export_sha256':sha(exports[31]),'destination_export_sha256':sha(exports[33]),'historical_bridge':{'gateway_export_sha256':sha(exports[33]),'old_endpoint_export_sha256':old_destination_digest,'exact_authenticated_payload_equal':True,'source_substitution_rejected':True,'bad_key_rejected':True,'active_core_damaged':True,'production_authorized':False},'normal_manager_payload_equal':True,'active_core_damaged':True,'source_unchanged':True,'wrong_key_and_substitution_rejected':True,'browser_export_sha256':browser_digest,'visual':visual,'production_authorized':False}


def restore_exact_crm_points(points,targets,projection,client,share,before,body,request,fields,tablecount,root,check,exports,bp):
    """Restore both actual independent emergency HTTP exports into exact signed destinations."""
    import re
    assert os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('SOKNA_DISPOSABLE_DB')=='YES'
    assert [t[3] for t in targets]==['sz_crm_pre_point','sz_crm_post_point']
    out=[]
    for (point,digest,schema,tables),dest in zip(points,targets):
        assert re.fullmatch('[a-f0-9]{64}',digest) and re.fullmatch('[a-f0-9]{64}',schema)
        raw=exports[tables];h=hashlib.sha256(raw).hexdigest();assert raw.startswith(b'SOKNA-SKB1\n')
        assert restore_exercise(dest,request,fields,tablecount,root,check,raw,bp,expected_tables=tables)
        _,api,auth,path=client(dest)
        assert projection(dest,api,auth,path)==before and api('ticket/link',body)==share
        assert hashlib.sha256((root(dest[2])/'core/schema.sql').read_bytes()).hexdigest()==schema
        if tables==33:assert api('registration/contact-profiles',{'event':body['event'],'phone':'+989120000001','after':None})['profiles']==[]
        out.append({'point_sha256':digest,'portable_sha256':h,'schema_sha256':schema,'tables':tables,'historical_unchanged':True,'restored':True,'transport':'independent_emergency_http'})
        check('CRM actual '+str(tables)+'-table emergency recovery point independently restored: history and finance unchanged',True)
    return out


def exercise_crm_browser(src,port,cfg,events,reservations,ids,phone,api,check,evidence,roles,client):
    """Real installed CRM v7 UI at both target widths; no simulated product or external provider."""
    from playwright.sync_api import sync_playwright,expect
    evidence.mkdir(parents=True,exist_ok=True)
    results=[];host,prefix=src[:2];url=f'https://{host}:{port}{prefix}/asset.php?name=registration.html'
    a,b,c=events;ra,rb,rc=reservations
    query={'event':a,'phone':phone,'after':None};detail=lambda i:{'event':a,'contact':i,'after':None}
    dense_phone='+989120000099';dense_ids=set()
    for i in range(51):
        cid=str(uuid.uuid4());dense_ids.add(cid);api('registration/contact-save',{'event':a,'contact':cid,'version':0,'first':'پرونده متراکم '+str(i),'last':'آزمایشی','phone':dense_phone,'key':uuid.uuid4().hex})
    with sync_playwright() as p:
        opts={'args':['--no-sandbox','--no-proxy-server','--host-resolver-rules=MAP *.qa.invalid 127.0.0.1, EXCLUDE localhost'],'headless':True}
        if os.getenv('SOKNA_CHROMIUM'):opts['executable_path']=os.environ['SOKNA_CHROMIUM']
        browser=p.chromium.launch(**opts)
        ctx=browser.new_context(ignore_https_errors=True,viewport={'width':320,'height':900})
        try:
            for width in (320,390,1440):
                page=ctx.new_page();page.set_viewport_size({'width':width,'height':900});page.set_default_timeout(25000);errors=[];page.on('pageerror',lambda e:errors.append(str(e)))
                writes=[]
                def trace(req):
                    u=urllib.parse.unquote(req.url)
                    if req.method=='POST' and any(x in u for x in ('registration/contact-save','registration/contact-link','route=hold','/api/hold','route=confirm','/api/confirm')):writes.append(u)
                page.on('request',trace)
                def shot(label):
                    f=evidence/f'crm-{label}-{width}.png';page.screenshot(path=str(f),animations='disabled');results.append({'name':f.name,'sha256':hashlib.sha256(f.read_bytes()).hexdigest()})
                    assert page.evaluate('document.documentElement.scrollWidth <= window.innerWidth + 1')
                def loc(i):return page.locator('#'+i)
                def accept(button):
                    page.once('dialog',lambda d:d.accept());button.click()
                def select(name):
                    loc('contact-profile-list').get_by_role('button',name=name,exact=False).click()
                    expect(loc('contact-profile-detail')).to_be_visible();expect(loc('contact-profile-name')).to_contain_text(name)
                try:
                    page.goto(url+'#event='+a)
                    if width==320:
                        expect(loc('login')).to_be_visible();loc('username').fill(cfg['admin_user']);loc('password').fill(cfg['admin_password']);loc('login').get_by_role('button',name='ورود').click()
                    expect(loc('event')).to_have_value(a);expect(loc('jump-sale')).to_be_visible();loc('jump-sale').click()
                    loc('first').fill('پیش‌نویس');loc('last').fill('ثبت‌نام آزمایشی');loc('phone').fill('۰۹۱۲۰۰۰۰۰۰۰');loc('quantity').fill('۲')
                    loc('contact-lookup').click();expect(loc('contact-profile-list').get_by_role('button')).to_have_count(2);expect(loc('contact-title')).to_be_focused();expect(loc('contact-rows').locator('article')).to_have_count(3)
                    shot('shared-phone');select('نام اصلاح شده');expect(loc('contact-profile-history')).to_contain_text('رویداد مخاطب 0')
                    shot('profile-history')
                    # Explicit unlink, then correction through selecting another profile, then restore original link.
                    row=loc('contact-profile-history').locator('article').filter(has_text='رویداد مخاطب 0');accept(row.get_by_role('button',name='قطع پیوند'))
                    expect(loc('contact-profile-status')).to_contain_text('تغییر پیوند ثبت شد');assert api('registration/contact-link-state',{'event':a,'reservation':ra})['contact'] is None
                    select('شخص دوم')
                    row=loc('contact-rows').locator('article').filter(has_text='نام تاریخی 0');accept(row.get_by_role('button',name='پیوند به پرونده انتخاب‌شده'))
                    expect(loc('contact-profile-status')).to_contain_text('تغییر پیوند ثبت شد');assert api('registration/contact-link-state',{'event':a,'reservation':ra})['contact']['id']==ids[1]
                    select('نام اصلاح شده');accept(row.get_by_role('button',name='پیوند به پرونده انتخاب‌شده'))
                    expect(loc('contact-profile-status')).to_contain_text('تغییر پیوند ثبت شد');assert api('registration/contact-link-state',{'event':a,'reservation':ra})['contact']['id']==ids[0]
                    expect(loc('first')).to_have_value('پیش‌نویس');expect(loc('last')).to_have_value('ثبت‌نام آزمایشی');expect(loc('quantity')).to_have_value('۲')
                    check(f'CRM installed browser {width}: shared phone, explicit unlink and correction without modifying sale draft',True)
                    # New independent dossier on a separate synthetic number, edit and test Enter safety.
                    number='+9891200000'+{320:'04',390:'02',1440:'03'}[width];loc('phone').fill(number);loc('contact-lookup').click();expect(loc('contact-profile-create')).to_be_visible();loc('contact-profile-create').click()
                    expect(loc('contact-profile-first')).to_be_focused();loc('contact-profile-first').fill('پرونده مرورگر');loc('contact-profile-last').fill('آزمایشی '+str(width));loc('contact-profile-first').press('Enter')
                    expect(loc('contact-profile-editor')).to_be_visible();assert not any('route=hold' in u or '/api/hold' in u for u in writes)
                    shot('editor')
                    accept(loc('contact-profile-save'));expect(loc('contact-profile-status')).to_contain_text('پرونده ذخیره شد');expect(loc('contact-profile-name')).to_contain_text('پرونده مرورگر')
                    q=query|{'phone':number};profiles=api('registration/contact-profiles',q)['profiles'];assert len(profiles)==1;cid=profiles[0]['id']
                    loc('contact-profile-edit').click();loc('contact-profile-first').fill('ویرایش مرورگر')
                    accept(loc('contact-profile-save'));expect(loc('contact-profile-status')).to_have_text('پرونده ذخیره شد؛ اطلاعات تاریخی رزروها تغییر نکرد.');expect(loc('contact-profile-editor')).to_be_hidden();expect(loc('contact-profile-edit')).to_be_enabled()
                    after=api('registration/contact-profiles',q)['profiles'];assert len(after)==1 and after[0]['id']==cid and after[0]['version']==2 and after[0]['first']=='ویرایش مرورگر'
                    expect(loc('first')).to_have_value('پیش‌نویس');expect(loc('last')).to_have_value('ثبت‌نام آزمایشی');expect(loc('quantity')).to_have_value('۲')
                    assert not any('route=hold' in u or '/api/hold' in u or 'route=confirm' in u or '/api/confirm' in u for u in writes)
                    assert not errors,errors
                    expect(loc('contact-profile-editor')).to_be_hidden();expect(loc('contact-profile-edit')).to_be_enabled();expect(loc('contact-profile-name')).to_be_focused();expect(loc('contact-review')).to_be_hidden()
                    shot('saved')
                    check(f'CRM installed browser {width}: create and edit independent dossier, Enter safe, no hold or confirmation',True)
                    loc('phone').fill(dense_phone);loc('contact-lookup').click();buttons=loc('contact-profile-list').get_by_role('button')
                    expect(buttons).to_have_count(8);expect(loc('contact-profile-more')).to_be_enabled();expect(loc('contact-profile-previous')).to_be_hidden()
                    first=buttons.all_text_contents();seen=list(first);assert len(set(first))==8
                    shot('dense-first')
                    for count in (8,8,8,8,8,3):
                        previous=buttons.first.inner_text();loc('contact-profile-more').click();expect(buttons.first).not_to_have_text(previous);expect(buttons).to_have_count(count);expect(loc('contact-profile-page')).to_be_focused();expect(loc('contact-profile-page')).to_be_in_viewport()
                        seen+=buttons.all_text_contents()
                    assert len(seen)==51 and len(set(seen))==51
                    expect(loc('contact-profile-more')).to_be_hidden();expect(loc('contact-profile-previous')).to_be_enabled()
                    buttons.first.click();expect(loc('contact-profile-name')).to_be_focused();expect(loc('contact-profile-name')).to_be_in_viewport();expect(buttons.first).to_have_attribute('aria-pressed','true')
                    for _ in range(6):
                        previous=buttons.first.inner_text();loc('contact-profile-previous').click();expect(buttons.first).not_to_have_text(previous);expect(buttons).to_have_count(8);expect(loc('contact-profile-page')).to_be_focused()
                    assert buttons.all_text_contents()==first
                    expect(loc('contact-profile-previous')).to_be_hidden()
                    check(f'CRM installed browser {width}: 51 profiles, bounded next/previous, visible selected history focus',True)
                    if width in (320,390):
                        exercise_uncertain_crm(page,ctx,url,cfg,a,b,api,width,check,shot)
                    assert not errors,errors
                finally:page.close()
            # Closed registration keeps the same server scope and a separate read-only lookup.
            # Close/reopen only a disposable event; never use a real provider or rewrite history.
            event_before=next(x for x in api('manage/list',{})['events'] if x['id']==a)
            before_profiles=api('registration/contact-profiles',query)
            before_detail=api('registration/contact-detail',detail(ids[0]))
            before_finance=api('report/summary',{'event':a})['finance']
            before_ticket=api('ticket/retrieve',{'event':a,'reservation':ra})
            closed=api('manage/action',{'id':a,'version':event_before['version'],'action':'close'})
            assert closed['version']==event_before['version']+1
            try:
                for role,width in (('manager',390),('registration',320)):
                    cx=ctx if role=='manager' else browser.new_context(ignore_https_errors=True,viewport={'width':width,'height':900})
                    cp=cx.new_page();cp.set_viewport_size({'width':width,'height':900});mutations=[]
                    def observe(req):
                        u=urllib.parse.unquote(req.url)
                        if req.method=='POST' and any(x in u for x in ('registration/contact-save','registration/contact-link','registration/contact-begin','registration/contact-resolve','route=hold','/api/hold','route=confirm','/api/confirm')):mutations.append(u)
                    cp.on('request',observe)
                    def cl(i):return cp.locator('#'+i)
                    try:
                        cp.goto(url+'#event='+a)
                        if role=='registration':
                            expect(cl('login')).to_be_visible();cl('username').fill('crm-fixture-staff');cl('password').fill('Synthetic CRM staff 1405!');cl('login').get_by_role('button',name='ورود').click()
                        expect(cl('event')).to_have_value(a);expect(cl('hold')).to_be_hidden();expect(cl('contact-independent')).to_be_visible()
                        expect(cl('event-state')).to_contain_text('ثبت‌نام بسته')
                        cl('contact-independent-phone').fill('۰۹۱۲۰۰۰۰۰۰۰');cl('contact-independent-phone').press('Enter')
                        expect(cl('contact-profile-list').get_by_role('button')).to_have_count(2 if role=='manager' else 1)
                        expect(cl('contact-title')).to_be_focused();expect(cl('contact-title')).to_be_in_viewport()
                        expect(cl('contact-profile-create')).to_be_hidden();expect(cl('contact-rows').get_by_role('button',name='استفاده از این نام')).to_have_count(0)
                        cl('contact-profile-list').get_by_role('button',name='نام اصلاح شده',exact=False).click()
                        expect(cl('contact-profile-name')).to_contain_text('نام اصلاح شده');expect(cl('contact-profile-edit')).to_be_hidden()
                        expect(cl('contact-profile-history').locator('article')).to_have_count(2 if role=='manager' else 1)
                        expect(cl('contact-profile-history').get_by_role('button',name='قطع پیوند')).to_have_count(0)
                        assert cl('phone').input_value()=='' and not mutations
                        if role=='registration':
                            assert cl('event').locator('option[value="'+c+'"]').count()==0
                            expect(cl('contact-profile-history')).not_to_contain_text('رویداد مخاطب 1')
                        assert cp.evaluate('document.documentElement.scrollWidth <= window.innerWidth + 1')
                        f=evidence/f'crm-closed-lookup-{role}-{width}.png';cp.screenshot(path=str(f),animations='disabled');results.append({'name':f.name,'sha256':hashlib.sha256(f.read_bytes()).hexdigest()})
                        cl('contact-close').click();expect(cl('contact-independent-lookup')).to_be_focused();expect(cl('contact-history')).to_be_hidden();expect(cl('contact-profile-list').get_by_role('button')).to_have_count(0)
                        assert not mutations
                        check(f'CRM closed event independent lookup {role} {width}: exact scoped history, no sale or dossier mutation',True)
                    finally:
                        cp.close()
                        if role!='manager':cx.close()
                assert api('registration/contact-profiles',query)==before_profiles and api('registration/contact-detail',detail(ids[0]))==before_detail
                assert api('report/summary',{'event':a})['finance']==before_finance and api('ticket/retrieve',{'event':a,'reservation':ra})==before_ticket
            finally:
                reopened=api('manage/action',{'id':a,'version':closed['version'],'action':'open'});assert reopened['version']==closed['version']+1
            dense=exercise_dense_report(src,port,cfg,api,roles,client,check,evidence,browser,ctx)
        finally:ctx.close();browser.close()
    return results,dense


def exercise_uncertain_crm(page,ctx,url,cfg,event,other,api,width,check,shot):
    """Use a real server response and lose only its delivery to the real browser."""
    import re
    from playwright.sync_api import expect
    loc=lambda i:page.locator('#'+i)
    number='+9891200000'+('70' if width==390 else '71')
    loc('phone').fill(number);loc('contact-lookup').click();expect(loc('contact-profile-create')).to_be_enabled();loc('contact-profile-create').click()
    loc('contact-profile-first').fill('نام خصوصی آزمون قطع پاسخ');loc('contact-profile-last').fill('پرونده نامطمئن')
    committed=width==390;captured=[]
    relay=ctx.new_page();relay.goto(url);page.bring_to_front()
    # The second real browser page uses the same authorized session and same
    # origin. Only the original response is dropped, not a simulated DB write.
    matcher=re.compile(r'(?:/api/registration/contact-save(?:\?|$)|[?&]route=registration(?:%2[fF]|/)contact-save(?:&|$))')
    def lose(route):
        req=route.request;captured.append(req.post_data_json)
        if committed:
            headers={k:v for k,v in req.all_headers().items() if k.lower() in ('content-type','x-csrf-token','x-sokna-ui-release')}
            result=relay.evaluate("""async ({url,headers,body})=>{if(new URL(url).origin!==location.origin)throw Error('wrong origin');const r=await fetch(url,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',headers,body});return {status:r.status,body:await r.json()};}""",{'url':req.url,'headers':headers,'body':req.post_data})
            assert result['status']==200 and result['body']=={'id':captured[0]['contact'],'version':1}
        route.abort('failed')
    try:
        # Opening a relay tab may clear an inactive form via visibility; restore
        # only the disposable draft before the actual write if necessary.
        if not loc('contact-profile-editor').is_visible():
            loc('contact-lookup').click();expect(loc('contact-profile-create')).to_be_enabled();loc('contact-profile-create').click()
            loc('contact-profile-first').fill('نام خصوصی آزمون قطع پاسخ');loc('contact-profile-last').fill('پرونده نامطمئن')
        page.route(matcher,lose);page.once('dialog',lambda d:d.accept());loc('contact-profile-save').click()
        expect(loc('contact-review')).to_be_visible();expect(loc('contact-review-finish' if committed else 'contact-review-fence')).to_be_enabled();expect(loc('contact-review-heading')).to_be_focused();expect(loc('contact-review-heading')).to_be_in_viewport();assert len(captured)==1
        page.unroute(matcher,lose)
        q={'event':event,'phone':number,'after':None};profiles=api('registration/contact-profiles',q)['profiles'];assert len(profiles)==(1 if committed else 0)
        if committed:assert profiles[0]['id']==captured[0]['contact']
        # Changing the search value must preserve sale draft and must not clear
        # the server marker. No person data is stored in browser storage.
        prior=[loc(x).input_value() for x in ('first','last','quantity')]
        loc('phone').fill('+989120000098');loc('contact-lookup').click();expect(loc('contact-profile-create')).to_be_visible();expect(loc('contact-profile-create')).to_be_disabled();expect(loc('contact-review-inline')).to_be_visible();expect(loc('contact-review-jump')).to_be_enabled();loc('contact-review-jump').click();expect(loc('contact-review-heading')).to_be_focused();expect(loc('contact-review-heading')).to_be_in_viewport()
        assert prior==[loc(x).input_value() for x in ('first','last','quantity')]
        storage=page.evaluate("JSON.stringify([Object.entries(localStorage),Object.entries(sessionStorage)])");assert number not in storage and 'نام خصوصی آزمون قطع پاسخ' not in storage
        shot('uncertain')
        switch_dialogs=[]
        def switch_dialog(d):
            switch_dialogs.append((d.type,d.message));d.accept() if d.type=='confirm' and d.message=='اطلاعات ثبت‌نشده این فرم پاک شود؟' else d.dismiss()
        page.on('dialog',switch_dialog)
        try:
            loc('event').select_option(other);expect(loc('event')).to_have_value(other);expect(loc('contact-review')).to_be_visible()
        finally:page.remove_listener('dialog',switch_dialog)
        assert switch_dialogs in ([],[('confirm','اطلاعات ثبت‌نشده این فرم پاک شود؟')]),switch_dialogs
        # Real logout, then fresh login and reload; the actor's marker is durable.
        logout=page.get_by_role('button',name='خروج',exact=True)
        expect(logout).to_be_enabled();logout.click()
        expect(loc('login')).to_be_visible();loc('username').fill(cfg['admin_user']);loc('password').fill(cfg['admin_password']);loc('login').get_by_role('button',name='ورود').click()
        expect(loc('contact-review')).to_be_visible();page.reload();expect(loc('contact-review')).to_be_visible()
        expect(loc('contact-review-finish' if committed else 'contact-review-fence')).to_be_enabled()
        loc('contact-review-check').click();expect(loc('contact-review-finish' if committed else 'contact-review-fence')).to_be_enabled()
        assert len(captured)==1
        resolve_dialogs=[]
        expected='پیگیری ثبت قطعی پایان یابد؟' if committed else 'درخواست قبلی فقط در صورت ثبت‌نشدن به‌طور قطعی مسدود شود؟ اگر قبلاً ثبت شده، نتیجه ثبت حفظ می‌شود.'
        def resolve_dialog(d):
            resolve_dialogs.append((d.type,d.message));d.accept() if d.type=='confirm' and d.message==expected else d.dismiss()
        page.on('dialog',resolve_dialog)
        try:loc('contact-review-finish' if committed else 'contact-review-fence').click();expect(loc('contact-review')).to_be_hidden()
        finally:page.remove_listener('dialog',resolve_dialog)
        assert resolve_dialogs==[('confirm',expected)],resolve_dialogs
        expect(loc('contact-review-receipt')).to_be_visible();expect(loc('contact-review-receipt-heading')).to_be_focused();expect(loc('contact-review-receipt-text')).to_contain_text('ثبت قبلی قطعی بود' if committed else 'درخواست ثبت‌نشده مسدود شد')
        expect(loc('contact-review-receipt-context')).to_contain_text('رویداد مبدأ:')
        source_title=loc('event').locator('option[value="'+event+'"]').inner_text()
        expect(loc('contact-review-receipt-context')).to_contain_text(source_title)
        shot('resolved-receipt')
        if committed:
            expect(loc('contact-review-receipt-origin')).to_be_visible()
            expect(loc('event')).to_have_value(other)
            expect(loc('hold')).to_be_visible();loc('first').fill('پیش‌نویس محفوظ رویداد دیگر')
            loc('contact-review-receipt-origin').click();expect(loc('event')).to_have_value(event);expect(loc('contact-review-receipt')).to_be_hidden()
            expect(loc('hold')).to_be_visible();expect(loc('phone')).to_be_focused()
            loc('event').select_option(other);expect(loc('first')).to_have_value('پیش‌نویس محفوظ رویداد دیگر');loc('first').fill('')
            check(f'CRM source event navigation {width}: explicit authorized origin and preserved other-event draft',True)
        else:
            expect(loc('contact-review-receipt-origin')).to_be_hidden();loc('contact-review-receipt-close').click();expect(loc('contact-review-receipt')).to_be_hidden();expect(loc('event')).to_be_focused()
        profiles=api('registration/contact-profiles',q)['profiles'];assert len(profiles)==(1 if committed else 0)
        if not committed:
            api.raw('registration/contact-save',captured[0],409)
            assert api('registration/contact-profiles',q)['profiles']==[]
        else:assert profiles[0]['id']==captured[0]['contact'] and profiles[0]['version']==1
        assert api('registration/contact-pending',{})['pending'] is None
        check(f'CRM actual response loss {width}: {"committed receipt" if committed else "unknown fenced before delayed request"}, survives phone/event/logout/reload, no duplicate or browser PII',True)
    finally:
        page.unroute(matcher,lose);relay.close()


def exercise_dense_report(src,port,cfg,api,roles,client,check,evidence,browser,manager_ctx):
    """Actual allocated event, real authorized report and Chromium PDF, not mocked report rows."""
    import re,subprocess
    from playwright.sync_api import sync_playwright,expect
    host,prefix=src[:2];url=f'https://{host}:{port}{prefix}/asset.php?name=reports.html'
    eid=str(uuid.uuid4());venue=str(uuid.uuid4());start=datetime.now(ZoneInfo('Asia/Tehran'))+timedelta(days=4)
    api('manage/save',{'id':eid,'version':0,'title':'گزارش متراکم آزمایشی','venue':'سالن آزمایشی','starts_at':start.strftime('%Y-%m-%dT%H:%M'),'ends_at':(start+timedelta(hours=2)).strftime('%Y-%m-%dT%H:%M'),'capacity':150,'slug':'dense-report-fixture','summary':'داده مصنوعی','price_irr':'650000'})
    sections=[];seat_ids=[];codes=[]
    for s in range(3):
        rows=[]
        for n in range(25):
            code=f'RPT{s*25+n+1:03d}';codes.append(code);seats=[]
            for t in range(2):
                sid=str(uuid.uuid4());seat_ids.append(sid);seats.append({'id':sid,'number':str(t+1),'offset':t,'state':'available'})
            rows.append({'id':str(uuid.uuid4()),'label':'ردیف '+code,'x':s*10,'y':n,'seats':seats})
        sections.append({'id':str(uuid.uuid4()),'name':'جایگاه آزمایشی '+str(s+1),'level':'همکف','kind':'seated','capacity':0,'x':s*10,'y':0,'rows':rows})
    layout={'sections':sections,'markers':[]}
    v=api('venues/save',{'id':venue,'revision':0,'name':'سالن متراکم آزمایشی','location':'محیط ایزوله','layout':layout,'key':uuid.uuid4().hex});assert v['capacity']==150
    state=api('venues/event',{'event':eid});typ=state['tariffs'][0]['id']
    a=api('venues/attach',{'event':eid,'version':state['version'],'venue':venue,'revision':v['revision'],'base':typ,'rules':[],'key':uuid.uuid4().hex});assert a['sales_enabled'] is True
    version=a['version']
    for action in ('schedule','open','publish'):
        result=api('manage/action',{'id':eid,'version':version,'action':action});version=result['version']
    for seat in (seat_ids[0],seat_ids[70],seat_ids[-1]):
        h=api('hold',{'event':eid,'first':'خریدار مصنوعی خصوصی','last':'نباید چاپ شود','phone':None,'source':'in_person','quantity':1,'places':[{'place':'seat:'+seat,'quantity':1}],'key':uuid.uuid4().hex})
        api('confirm',{'event':eid,'reservation':h['reservation_id'],'amount_irr':'650000','method':'cash','reference':None,'key':uuid.uuid4().hex})
    manager=api('report/summary',{'event':eid});assert manager['confirmed_people']==3 and manager['finance']['sales_irr']=='1950000' and len(manager['seating']['groups']['row'])==75
    username='dense-report-reader';password='Synthetic report reader 1405!'
    api('iam/create',{'manager_username':cfg['admin_user'],'manager_password':cfg['admin_password'],'username':username,'password':password,'role':roles['stage-report-reader'],'events':[eid]})
    _,reader,_,_=client(src,username,password);restricted=reader('report/summary',{'event':eid})
    assert restricted['finance'] is None and 'online_payments' not in restricted and len(restricted['seating']['groups']['row'])==75 and all('sales_irr' not in row for group in restricted['seating']['groups'].values() for row in group)
    output=[]
    for financial,user,pw in [(True,cfg['admin_user'],cfg['admin_password']),(False,username,password)]:
        ctx=manager_ctx if financial else browser.new_context(ignore_https_errors=True,viewport={'width':1440,'height':900})
        page=ctx.new_page();page.set_viewport_size({'width':1440,'height':900});page.set_default_timeout(25000)
        try:
            page.goto(url+'#event='+eid)
            if not financial:
                expect(page.locator('#login')).to_be_visible();page.locator('#username').fill(user);page.locator('#password').fill(pw);page.locator('#login').get_by_role('button',name='ورود').click()
            expect(page.locator('#event')).to_have_value(eid);expect(page.locator('#seat-report')).to_be_visible();expect(page.locator('#report-print')).to_be_enabled()
            if financial:expect(page.locator('#finance .report-net')).to_be_visible()
            else:expect(page.locator('#finance')).to_be_hidden()
            reads=[]
            def trace(req):
                u=urllib.parse.unquote(req.url)
                if req.method=='POST' and ('route=report/summary' in u or u.endswith('/api/report/summary')):reads.append(req.post_data_json['event'])
            page.on('request',trace)
            page.evaluate("()=>{window.__densePrint=false;window.__denseOriginal=window.print;window.print=()=>{window.__densePrint=true;};}")
            page.locator('#report-print').click();page.wait_for_function('window.__densePrint===true')
            assert reads==[eid]
            page.emulate_media(media='print');snap=page.locator('#report-print-snapshot');expect(snap).to_be_visible()
            table=snap.locator('table.report-dense-table');expect(table).to_have_count(1);expect(table.locator('tbody tr')).to_have_count(75)
            assert table.locator('thead').evaluate("e=>getComputedStyle(e).display==='table-header-group'")
            assert table.locator('tbody tr').first.evaluate("e=>getComputedStyle(e).breakInside==='avoid' && getComputedStyle(e).direction==='rtl'")
            assert table.locator('tbody tr td').first.evaluate("e=>parseFloat(getComputedStyle(e).fontSize)>=13")
            assert snap.locator('.report-seat-sales').count()==(79 if financial else 0)
            assert 'خریدار مصنوعی خصوصی' not in snap.inner_text() and 'نباید چاپ شود' not in snap.inner_text()
            # Chromium can dispatch afterprint while generating PDF; the product
            # deliberately clears its transient snapshot on that event. Check DOM
            # authorization before rendering, then check the resulting PDF separately.
            header_count=table.locator('thead tr').last.locator('th').count()
            assert header_count==(3 if financial else 2),(financial,header_count)
            f=evidence/('dense-report-'+('financial' if financial else 'reader')+'.pdf');raw=page.pdf(path=str(f),prefer_css_page_size=True,print_background=True,display_header_footer=False)
            assert raw.startswith(b'%PDF-') and b'%%EOF' in raw[-128:]
            page_count=len(re.findall(rb'/Type\s*/Page\b',raw));assert page_count>=3
            extracted=subprocess.check_output(['pdftotext','-layout',str(f),'-']).decode('utf-8')
            pages=[x for x in extracted.split('\f') if x.strip()];assert len(pages)==page_count
            found=re.findall(r'RPT[0-9]{3}',extracted);assert sorted(found)==sorted(codes),(len(found),len(codes),set(codes)-set(found))
            # Each page with any dense rows must retain the repeated header.
            # pdftotext may apply bidi ordering, so use the numeric group count
            # and the Persian heading in either logical or visual order.
            row_pages=[x for x in pages if re.search(r'RPT[0-9]{3}',x)]
            assert len(row_pages)>=2 and all(('۷۵' in x or '75' in x) for x in row_pages)
            assert len(found)==75,(financial,len(found))
            # PDF geometry, not only text completeness: the final row and
            # following tariff heading must never occupy overlapping bands.
            import xml.etree.ElementTree as ET
            bbox=subprocess.check_output(['pdftotext','-bbox',str(f),'-'])
            pdf_pages=ET.fromstring(bbox).findall('.//{*}page')
            last_row=[(i,float(w.attrib['yMax'])) for i,pg in enumerate(pdf_pages) for w in pg.findall('{*}word') if w.text=='RPT075']
            tariff=[(i,float(w.attrib['yMin'])) for i,pg in enumerate(pdf_pages) for w in pg.findall('{*}word') if w.text in ('تعرفه','هفرعت')]
            assert len(last_row)==1 and tariff,(financial,last_row,tariff)
            end_i,end_y=last_row[0];head_i,head_y=tariff[-1]
            assert head_i>end_i or head_i==end_i and head_y>=end_y+1,(financial,last_row,tariff[-1])
            output.append({'name':f.name,'sha256':hashlib.sha256(raw).hexdigest(),'pages':page_count,'row_pages':len(row_pages),'rows':75,'financial':financial,'all_rows_once':True,'fresh_authorized_read':True})
            page.emulate_media(media='screen');page.evaluate("()=>{window.print=window.__denseOriginal;window.dispatchEvent(new Event('afterprint'));}");expect(snap).to_have_count(0)
            check('dense actual allocated report '+('financial' if financial else 'restricted reader')+': 75 rows, multipage, repeated heading, no buyer data',True)
        finally:
            page.close()
            if not financial:ctx.close()
    return output

def exercise_crm_routing(package,inventory,targets,request,fields,tablecount,root,check,sql=None,port=None,evidence=None,php=None,env=None):
    """Same exact signed v7 archive on the remaining host topologies.
    All v3 destinations intentionally use the direct gateway even if rewrite is available.
    Test only that contract, not claim that v7 selects a different transport.
    """
    import urllib.parse
    receipt=exercise(package,inventory,targets,request,fields,tablecount,root,check)
    inv=json.loads(Path(inventory).read_text());result=[]
    for host,prefix,web,db,mode in targets:
        assert inv['schema_profile']=='allocation-crm-v7' and tablecount(db)==33
        assert hashlib.sha256((root(web)/'core/schema.sql').read_bytes()).hexdigest()==inv['schema_sha256']
        assert (root(web)/'routing-mode.json').is_file()
        result.append({'db':db,'prefix':prefix,'transport':'direct','schema_tables':33,'schema_sha256':inv['schema_sha256']})
        check(db+' exact v7 schema, chosen direct gateway and private root',True)
    receipt['routes']=result
    if sql is not None:
        target=next(t for t in targets if t[3]=='sz_crm_scope')
        receipt['acl_transition']=exercise_crm_acl_transition(target,request,fields,sql,check)
    if evidence is not None:
        target=next(t for t in targets if t[3]=='sz_crm_sub')
        receipt['iam_finance_browser']=exercise_iam_finance_browser(target,port,fields,root,check,evidence,php,env,sql)
    return receipt

def exercise_crm_acl_transition(target,request,fields,sql,check):
    """Only on a disposable v7 database. The production IAM roles do not
    delegate installation-manager. Model the loss/restoration of the exact
    event scope and epoch through fixture SQL, then exercise real web auth,
    receipts, ACL and delayed mutation guards without altering the product.
    """
    assert os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('SOKNA_DISPOSABLE_DB')=='YES'
    host,prefix,web,db,mode=target;cfg=fields(db)
    assert db=='sz_crm_scope' and cfg['db_name']==db and cfg['db_user']=='sz_qa' and cfg['db_host']=='127.0.0.1'
    path=lambda op:prefix+'/api.php?route='+urllib.parse.quote(op,safe='')
    def login():
        st,b,h=request(host,path('session'));assert st==200
        auth={'Cookie':h['Set-Cookie'].split(';')[0],'X-CSRF-Token':json.loads(b)['csrf']}
        st,b,h=request(host,path('login'),extra=auth,jsonbody={'username':cfg['admin_user'],'password':cfg['admin_password']});assert st==200 and json.loads(b)['authenticated']
        return {'Cookie':h.get('Set-Cookie',auth['Cookie']).split(';')[0],'X-CSRF-Token':json.loads(b)['csrf']}
    def call(auth,op,body,status=200):
        st,b,_=request(host,path(op),extra=auth,jsonbody=body);assert st==status,(op,st,status,b[:150]);return json.loads(b)
    auth=login()
    start=datetime.now(ZoneInfo('Asia/Tehran'))+timedelta(days=4)
    events=[str(uuid.uuid4()),str(uuid.uuid4())]
    for i,e in enumerate(events):
        call(auth,'manage/save',{'id':e,'version':0,'title':'CRM ACL آزمایشی '+str(i),'venue':'آزمایشگاه','starts_at':start.strftime('%Y-%m-%dT%H:%M'),'ends_at':(start+timedelta(hours=2)).strftime('%Y-%m-%dT%H:%M'),'capacity':3,'slug':'acl-transition-'+str(i),'summary':'داده مصنوعی','price_irr':'650000'})
    a,b=events
    phone='+989120000072'
    command={'event':a,'contact':str(uuid.uuid4()),'version':0,'first':'پرونده محرمانه مصنوعی','last':'آزمایش مجوز','phone':phone,'key':uuid.uuid4().hex}
    # Commit a mutation, leave its receipt pending as if the response were lost.
    call(auth,'registration/contact-begin',{'scope':'contact-save','command':command})
    assert call(auth,'registration/contact-save',command)=={'id':command['contact'],'version':1}
    actor=sql("SELECT id FROM sz_crm_scope.users WHERE username='qa-manager' AND enabled=1")
    assert str(uuid.UUID(actor))==actor
    assert sql(f"SELECT COUNT(*) FROM sz_crm_scope.event_access WHERE user_id='{actor}' AND event_id='{a}'")=='1'
    # Fixture-only revocation with the same epoch invalidation as ordinary IAM.
    sql(f"START TRANSACTION;DELETE FROM sz_crm_scope.event_access WHERE user_id='{actor}' AND event_id='{a}';UPDATE sz_crm_scope.users SET auth_epoch=auth_epoch+1 WHERE id='{actor}';COMMIT;")
    call(auth,'registration/contact-pending',{},401)
    restricted=login()
    pending=call(restricted,'registration/contact-pending',{})
    assert pending=={'available':True,'pending':None,'restricted':True,'outcome':None}
    assert call(restricted,'registration/contact-profiles',{'event':b,'phone':phone,'after':None})['profiles']==[]
    call(restricted,'registration/contact-detail',{'event':b,'contact':command['contact'],'after':None},403)
    call(restricted,'registration/contact-resolve',{'key':command['key'],'fence':True},403)
    new=command|{'event':b,'contact':str(uuid.uuid4()),'key':uuid.uuid4().hex}
    call(restricted,'registration/contact-begin',{'scope':'contact-save','command':new},409)
    sql(f"START TRANSACTION;INSERT INTO sz_crm_scope.event_access(user_id,event_id) VALUES('{actor}','{a}');UPDATE sz_crm_scope.users SET auth_epoch=auth_epoch+1 WHERE id='{actor}';COMMIT;")
    call(restricted,'registration/contact-pending',{},401)
    auth=login();pending=call(auth,'registration/contact-pending',{})
    assert pending['restricted'] is False and pending['pending']['key']==command['key'] and pending['outcome']=={'state':'committed','receipt':{'id':command['contact'],'version':1}}
    assert call(auth,'registration/contact-resolve',{'key':command['key'],'fence':True})==pending['outcome']
    assert call(auth,'registration/contact-pending',{})['pending'] is None
    profiles=call(auth,'registration/contact-profiles',{'event':a,'phone':phone,'after':None,'limit':8})['profiles']
    assert len(profiles)==1 and profiles[0]['id']==command['contact'] and profiles[0]['version']==1
    call(auth,'registration/contact-profiles',{'event':a,'phone':phone,'after':None,'limit':51},400)
    call(auth,'registration/contact-profiles',{'event':a,'phone':phone,'after':None,'limit':None},400)
    check('CRM actual epoch revocation hides prior intent and data; restoration reveals exact committed receipt, no second mutation',True)
    return {'fixture':'disposable_scope_and_epoch_transition','stale_sessions_rejected':True,'restricted_metadata_hidden':True,'new_mutation_blocked':True,'receipt_restored':True,'same_identity_once':True}


def exercise_iam_finance_browser(target,port,fields,root,check,evidence,php,env,sql):
    """Affected IAM/finance workflows on a separate exact v7 installed subdomain.
    Provider remains unqualified. Dense rows come from real core and disposable
    DB, not interception or fabricated browser response. No shared fixture reset.
    """
    import subprocess,re
    from playwright.sync_api import sync_playwright,expect
    assert os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('SOKNA_DISPOSABLE_DB')=='YES'
    host,prefix,web,db,_=target;cfg=fields(db);assert db=='sz_crm_sub' and cfg['db_name']==db and cfg['db_host']=='127.0.0.1' and cfg['db_user']=='sz_qa'
    private=root(web);evidence.mkdir(parents=True,exist_ok=True)
    base=f'https://{host}:{port}{prefix}'
    images=[];verified=[]
    def passed(label):
        check('v7 IAM/finance '+label,True);verified.append(label)
    def shot(page,name,selector=None):
        if selector:
            target=page.locator(selector);expect(target).to_be_visible();target.evaluate("e=>e.scrollIntoView({block:'center'})")
            expect(target).to_be_in_viewport()
            card=page.locator('#payment-rows .payment-case').last if selector=='#payment-bottom-nav' else page.locator('#payment-rows .payment-case').first
            expect(card).to_be_in_viewport()
        f=evidence/('iam-finance-'+name+'.png');page.screenshot(path=str(f),animations='disabled');images.append({'name':f.name,'sha256':hashlib.sha256(f.read_bytes()).hexdigest()})
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth+1')
    def login(page,user,pw):
        expect(page.locator('#login')).to_be_visible()
        page.locator('#username').fill(user);page.locator('#password').fill(pw);page.locator('#login button').click()
    def call(page,route,body=None,status=200):
        r=page.evaluate("""async ({route,body})=>{const s=await fetch('api/session').then(r=>r.json());const r=await fetch('api/'+route,body===null?{}:{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrf},body:JSON.stringify(body)});return [r.status,await r.json()]}""",{'route':route,'body':body})
        assert r[0]==status,(route,r[0],status);return r[1]
    with sync_playwright() as pw:
        opts={'headless':True,'args':['--no-sandbox','--no-proxy-server','--host-resolver-rules=MAP *.qa.invalid 127.0.0.1, EXCLUDE localhost']}
        if os.getenv('SOKNA_CHROMIUM'):opts['executable_path']=os.environ['SOKNA_CHROMIUM']
        browser=pw.chromium.launch(**opts)
        ctx=browser.new_context(ignore_https_errors=True,viewport={'width':390,'height':900})
        try:
            page=ctx.new_page();page.set_default_timeout(25000);page.goto(base+'/asset.php?name=users.html');login(page,cfg['admin_user'],cfg['admin_password']);expect(page.locator('#work')).to_be_visible()
            eid=str(uuid.uuid4());start=datetime.now(ZoneInfo('Asia/Tehran'))+timedelta(days=4)
            r=call(page,'manage/save',{'id':eid,'version':0,'title':'گزارش مالی آزمایشی ۱۳۹','venue':'آزمایشگاه','starts_at':start.strftime('%Y-%m-%dT%H:%M'),'ends_at':(start+timedelta(hours=2)).strftime('%Y-%m-%dT%H:%M'),'capacity':100,'slug':'qa139-dense-finance','summary':'داده مصنوعی','price_irr':'125000'})
            for act in ('schedule','open','publish'):r=call(page,'manage/action',{'id':eid,'version':r['version'],'action':act})
            page.reload();expect(page.locator('#work')).to_be_visible();expect(page.locator('#add')).to_be_enabled()
            directory=call(page,'iam/lifecycle/list',{});roles={r['name']:r['id'] for r in directory['roles']}
            name='qa139-lifecycle';first='Synthetic staff 139 password!';second='Synthetic changed 139 password!';third='Synthetic restored 139 password!'
            loc=lambda id:page.locator('#'+id);row=loc('rows').locator('article').filter(has_text=name)
            writes=[]
            def trace(req):
                u=urllib.parse.unquote(req.url)
                if req.method=='POST' and any(x in u for x in ('iam/create','iam/lifecycle/role','iam/lifecycle/password','iam/lifecycle/disable','iam/lifecycle/reenable')):writes.append(u)
            page.on('request',trace)
            def submit():
                loc('manager-name').fill(cfg['admin_user']);loc('manager-pass').fill(cfg['admin_password']);loc('submit').click()
            def message(value):
                expect(loc('note')).to_contain_text(value);expect(loc('editor')).to_be_hidden()
            def reveal():
                expect(loc('show-confirmed-account')).to_be_focused();loc('show-confirmed-account').click();expect(row).to_be_focused();expect(loc('search')).to_have_value(name);expect(loc('status')).to_have_value('all')
            loc('search').fill('qa139-hidden');loc('add').click();loc('new-name').fill(name);loc('new-pass').fill(first);loc('role').select_option(roles['stage-registration']);loc('scopes').locator(f'input[value="{eid}"]').check()
            match=re.compile(r'(?:/api/iam/lifecycle/list(?:\?|$)|[?&]route=iam(?:%2[fF]|/)lifecycle(?:%2[fF]|/)list(?:&|$))')
            page.route(match,lambda route:route.abort('failed'));submit()
            message('حساب ایجاد شد');expect(loc('refresh')).to_be_focused();assert len(writes)==1
            shot(page,'create-read-outage-390');page.unroute(match);loc('refresh').click()
            message('حساب ایجاد شد');expect(loc('search')).to_have_value('qa139-hidden');expect(row).to_have_count(0);assert len(writes)==1
            reveal();passed('create committed, directory outage, exact read-only retry, hidden target and focus')
            # Extend the already required real IAM transition; no extra manager reauth.
            draft_ctx=browser.new_context(ignore_https_errors=True,viewport={'width':390,'height':900})
            try:
                draft=draft_ctx.new_page();draft.goto(base+'/asset.php?name=registration.html#event='+eid);login(draft,name,first)
                expect(draft.locator('#event')).to_have_value(eid);expect(draft.locator('#hold')).to_be_visible()
                draft.locator('#first').fill('پیش نویس مصنوعی ۱۴۵');draft.locator('#last').fill('تغییر مجوز')
                prior_draft=call(page,'report/summary',{'event':eid})
                row.get_by_role('button',name='نقش و رویدادها').click();loc('role').select_option(roles['stage-report-reader']);expect(loc('scopes').locator(f'input[value="{eid}"]')).to_be_checked();submit()
                message('نقش و رویدادهای مجاز تغییر کردند');expect(row).to_be_focused();expect(loc('search')).to_have_value(name);shot(page,'role-390')
                # The old tab must fail closed on its next attempted mutation.
                draft.locator('#submit-hold').click();expect(draft.locator('#work')).to_be_hidden()
                expect(draft.locator('#first')).to_have_value('');expect(draft.locator('#last')).to_have_value('')
                expect(draft.locator('#refresh')).to_be_visible();draft.locator('#refresh').click()
                login(draft,name,first);expect(draft.locator('#logout')).to_be_visible()
                expect(draft.locator('#work')).to_be_hidden();expect(draft.locator('#note')).to_contain_text('مجوز ثبت‌نام و فروش ندارید')
                assert 'پیش نویس مصنوعی ۱۴۵' not in draft.evaluate('JSON.stringify([localStorage,sessionStorage])')
                after_draft=call(page,'report/summary',{'event':eid})
                assert after_draft['held_people']==prior_draft['held_people']==0 and after_draft['confirmed_people']==prior_draft['confirmed_people']==0 and after_draft['finance']==prior_draft['finance']
                shot(draft,'registration-role-revoked-390')
                passed('live registration draft cleared after actual role change; stale write denied, fresh role restricted, ledger unchanged')
            finally:draft_ctx.close()
            # A genuinely authenticated limited account cannot read the manager's directory.
            limited=browser.new_context(ignore_https_errors=True,viewport={'width':390,'height':900})
            try:
                lp=limited.new_page();lp.goto(base+'/asset.php?name=reports.html');login(lp,name,first);expect(lp.locator('#report')).to_be_visible()
                call(lp,'iam/lifecycle/list',{},403)
                row.get_by_role('button',name='تغییر رمز').click();loc('new-pass').fill(second);submit()
                message('رمز حساب تغییر کرد');expect(row).to_be_focused()
                # Epoch invalidates the prior real session before any new reads.
                old=call(lp,'session');assert old['authenticated'] is False
            finally:limited.close()
            page.set_viewport_size({'width':1440,'height':900});loc('status').select_option('active')
            row.get_by_role('button',name='غیرفعال‌کردن').click();submit();message('حساب غیرفعال شد');expect(loc('status')).to_have_value('active');expect(row).to_have_count(0);shot(page,'disable-hidden-1440');reveal()
            loc('status').select_option('inactive');row.get_by_role('button',name='فعال‌سازی مجدد').click();loc('new-pass').fill(third);submit();message('حساب دوباره فعال شد');expect(loc('status')).to_have_value('inactive');expect(row).to_have_count(0);reveal();shot(page,'reenable-1440')
            final=next(u for u in call(page,'iam/lifecycle/list',{})['users'] if u['username']==name)
            assert final['epoch']=='5' and final['enabled'] and final['event_ids']==[eid] and final['roles']==['stage-report-reader'] and len(writes)==5
            passed('role/password/disable/reenable exact epoch, filter and target focus, stale session denied')
            # Installed classes create real payment intents without configuring or calling providers.
            seed=r'''require $argv[1].'/core/TransactionCore.php';require $argv[1].'/core/Installer.php';require $argv[1].'/core/PaymentDecision.php';
if(PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||getenv('SOKNA_DISPOSABLE_DB')!=='YES')throw new RuntimeException('fixture only');
$root=$argv[1];$cfg=json_decode(file_get_contents($root.'/config.json'),true,32,JSON_THROW_ON_ERROR);$db=$cfg['db'];
if($db['db_name']!=='sz_crm_sub'||$db['db_user']!=='sz_qa'||$db['db_host']!=='127.0.0.1')throw new RuntimeException('fixture database');
$schema=file_get_contents($root.'/core/schema.sql');$p=\SoknaEvents\Install\Installer::connectSchema($db,$schema,hash('sha256',$schema));$c=new \SoknaEvents\SharedHost\TransactionCore($p,true,true);$ring=new \SoknaEvents\TicketKeyring($cfg['keys'],'initial');$event=$argv[2];$q=$p->prepare('SELECT id FROM ticket_types WHERE event_id=?');$q->execute([$event]);$type=$q->fetchColumn();$provider='qa139-dense';$ids=[];
for($n=0;$n<67;$n++){$phone=sprintf('+98912%07d',1390000+$n);$key=bin2hex(random_bytes(16));$quote=$c->quotePublic(['event'=>$event,'type'=>$type,'quantity'=>1,'code'=>null]);$h=$c->holdPublic($phone,['event'=>$event,'type'=>$type,'quantity'=>1,'code'=>null,'first'=>'QA','last'=>'Dense','key'=>$key,'event_version'=>$quote['event_version'],'expected_amount_irr'=>$quote['amount_irr']]);$r=$c->preparePayment($phone,$h['reservation_id'],$key,$provider);$id=$r['intent'];$c->claimPaymentDispatch($id);$a='qa139-authority-'.$n;$c->bindPaymentAuthority($id,$provider,$a);if($n<7){$verified=$n<5;$c->reconcilePayment($id,['intent'=>$id,'provider'=>$provider,'authority'=>$a,'outcome'=>$verified?'verified':'definite_failure','amount_irr'=>$verified?'125000':null,'receipt'=>$verified?'qa139-receipt-'.$n:null],$ring->activeCrypto());}$ids[]=$id;}
echo json_encode($ids,JSON_THROW_ON_ERROR);'''
            ids=json.loads(subprocess.check_output([*php,'-r',seed,str(private),eid],env=env,timeout=60));assert len(set(ids))==67
            page.goto(base+'/asset.php?name=reports.html#event='+eid);expect(page.locator('#event')).to_have_value(eid);expect(page.locator('#payment-worklist')).to_be_visible()
            caps=call(page,'session');assert caps['payment_reconcile_receipt'] is True and not caps.get('payment_poll',False)
            aggregate=call(page,'report/summary',{'event':eid});assert aggregate['online_payments']['receipts_irr']=='625000'
            cases=page.locator('#payment-rows .payment-case')
            for filt,sizes in [('attention',[30,30]),('all',[30,30,7])]:
                page.locator('#payment-filter').select_option(filt);page.locator('#payment-load').click()
                cursor=None;seen=[]
                for i,n in enumerate(sizes):
                    api=call(page,'payment/worklist',{'event':eid,'filter':filt,'after':cursor,'limit':30})
                    expect(cases).to_have_count(n)
                    page.wait_for_function("(r)=>[...document.querySelectorAll('#payment-rows .payment-case')].every((e,i)=>e.textContent.includes(r[i]))",arg=[x['reservation_id'] for x in api['rows']])
                    seen.extend(x['id'] for x in api['rows']);cursor=api['next']
                    if i==0:shot(page,f'{filt}-first-1440','#payment-page')
                    if cursor:
                        page.locator('#payment-next').click();expect(page.locator('#payment-page')).to_be_focused()
                expect(page.locator('#payment-next')).to_be_hidden()
                assert sorted(seen)==sorted(ids if filt=='all' else ids[7:])
                page.set_viewport_size({'width':390,'height':900});shot(page,f'{filt}-bottom-390','#payment-bottom-nav')
                page.locator('#payment-bottom-prev').click();expect(page.locator('#payment-page')).to_be_focused();expect(cases).to_have_count(30)
                shot(page,f'{filt}-previous-390','#payment-page');page.set_viewport_size({'width':1440,'height':900})
                passed(f'{filt} exact real pagination, all rows once, previous')
            limited=browser.new_context(ignore_https_errors=True,viewport={'width':390,'height':900})
            try:
                lp=limited.new_page();lp.goto(base+'/asset.php?name=reports.html#event='+eid);login(lp,name,third);expect(lp.locator('#report')).to_be_visible()
                expect(lp.locator('#payment-worklist')).to_be_hidden();expect(lp.locator('#payment-reconcile-panel')).to_be_hidden()
                call(lp,'payment/worklist',{'event':eid,'filter':'all','after':None,'limit':30},403);call(lp,'payment/reconcile-pending',{},403)
                passed('restricted real browser hides financial worklist and exact receipt API rejects')
            finally:limited.close()
            assert call(page,'report/summary',{'event':eid})['online_payments']==aggregate['online_payments']
            passed('read-only dense worklist preserves exact ledger; provider unqualified')
            from test_staff_reconcile_browser import exercise as staff_reconcile
            reconcile=staff_reconcile(target,port,private,php,env,sql,eid,browser,evidence,check)
        finally:ctx.close();browser.close()
    return {'checks':verified,'visual':images,'all':67,'attention':60,'provider_calls':'none','staff_reconcile':reconcile,'production_authorized':False}
