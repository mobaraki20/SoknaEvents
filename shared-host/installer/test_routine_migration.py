"""EUX08: real routine additive migration on the existing disposable installer fixture.
Uses the existing signer, actual DB fingerprint and actual HTTP/Chromium, no owner material.
"""
import hashlib,json,os,re,shutil,subprocess,tempfile,urllib.parse,uuid
from pathlib import Path
from datetime import datetime,timedelta
from zoneinfo import ZoneInfo

def run_migration(root, cfg, scratch, php, env, source, check, http=None, browser=None):
    assert os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('SOKNA_DISPOSABLE_DB')=='YES'
    assert (http is None)!=(browser is None) and scratch=='sz_migration_plan' and cfg['db_name'] in ('sz_v3_nested','sz_v3_browser_direct') and cfg['db_host']=='127.0.0.1' and cfg['db_user']=='sz_qa'
    commit=os.environ['GITHUB_SHA'];assert re.fullmatch('[a-f0-9]{40}',commit)
    root=Path(root).resolve();state=json.loads((root/'release-state.json').read_text());current=state['current'];assert state['phase']=='ready' and current==('baseline' if http else 'qa-routine-browser')
    schema=(root/'core/schema.sql').read_bytes();sha=lambda b:hashlib.sha256(b).hexdigest();assert sha(schema)==state['schema']
    target='qa-eux08-migrated';seq=state['high_water']+1
    ddl=['ALTER TABLE events ADD COLUMN qa_optional_note VARCHAR(40) NULL','ALTER TABLE media_assets ADD COLUMN qa_optional_label VARCHAR(40) NULL']
    php_plan=r'''require $argv[1].'/core/TransactionCore.php';require $argv[1].'/core/Installer.php';require $argv[1].'/control/MigrationJournal.php';$d=json_decode(stream_get_contents(STDIN),true,16,JSON_THROW_ON_ERROR);$s=file_get_contents($argv[1].'/core/schema.sql');$cfg=$d['cfg'];$p=\SoknaEvents\Install\Installer::connectSchema($cfg,$s,hash('sha256',$s));$cfg['db_name']=$d['scratch'];$q=\SoknaEvents\Install\Installer::connectSchema($cfg,$s,hash('sha256',$s));if((int)$q->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn()!==0)throw new RuntimeException('fixture scratch not empty');$engine=stripos($q->query('SELECT VERSION()')->fetchColumn(),'MariaDB')!==false?'mariadb':'mysql';$method=new ReflectionMethod(\SoknaEvents\Install\Installer::class,'statements');foreach($method->invoke(null,$s,$engine) as $sql)$q->exec($sql);$fp=\SoknaEvents\Update\MigrationJournal::fingerprint($p);if($fp!==\SoknaEvents\Update\MigrationJournal::fingerprint($q))throw new RuntimeException('scratch fingerprint mismatch');$steps=[];foreach($d['ddl'] as $sql){$q->exec($sql);$next=\SoknaEvents\Update\MigrationJournal::fingerprint($q);$steps[]=['sql'=>$sql,'before'=>$fp,'after'=>$next];$fp=$next;}echo json_encode(['engine'=>$engine,'steps'=>$steps],JSON_THROW_ON_ERROR);'''
    payload={'cfg':{k:str(cfg[k]) for k in ('db_host','db_port','db_name','db_user','db_password')},'scratch':scratch,'ddl':ddl}
    plan_data=json.loads(subprocess.check_output([*php,'-r',php_plan,str(root)],input=json.dumps(payload).encode(),env=env,timeout=60))
    check('routine migration exact scratch fingerprint uses actual '+plan_data['engine'],True)
    steps=plan_data['steps'];new_schema=schema.rstrip()+b'\n'+(';\n'.join(ddl)+';\n').encode();target_hash=sha(new_schema)
    plan={'format':'sokna-events-migration-plan-v1','product':'sokna-events','from':state['schema'],'to':target_hash,'steps':steps}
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
                        page.set_viewport_size({'width':width,'height':900});page.evaluate('document.fonts.ready');check('migration '+name+' RTL viewport '+str(width),page.evaluate("document.documentElement.dir==='rtl'&&document.documentElement.scrollWidth<=innerWidth+1"));page.screenshot(path=str(evidence/f'{name}-{width}.png'),full_page=True,animations='disabled')
                    page.set_viewport_size({'width':390,'height':900})
                q.locator('#archive').set_input_files({'name':'migration-fixture.zip','mimeType':'application/zip','buffer':raw});expect(q.locator('#migration-note')).to_be_visible();expect(q.locator('#verified')).to_contain_text('۲');expect(q.locator('#start')).to_be_enabled();shot(q,'migration-preview')
                aborted=[]
                def fault(r):
                    body=r.request.post_data_buffer or b''
                    if r.request.method=='POST' and re.search(rb'name="phase"\r?\n\r?\nmigration-1\r?\n',body):aborted.append(True);r.abort('failed');return
                    r.continue_()
                q.route(url,fault);q.locator('#start').click();expect(q.locator('#error')).to_contain_text('ادامه خودکار متوقف شده است',timeout=90000);expect(q.locator('#migration-count')).to_have_text('۱ از ۲ مرحله ثبت شده');expect(q.locator('#cancel')).to_be_hidden();expect(q.locator('#step-migration')).to_have_attribute('aria-current','step');check('actual browser interrupted after first DDL without repeating it',len(aborted)==3);shot(q,'migration-checkpoint');ctx.close()
                ctx=b.new_context(ignore_https_errors=True,viewport={'width':390,'height':900});q=ctx.new_page();q.on('pageerror',lambda e:errors.append(str(e)));q.goto(url);expect(q.locator('#reauth')).to_be_visible();shot(q,'migration-reauth');q.locator('#login-user').fill(cfg['admin_user']);q.locator('#login-password').fill(cfg['admin_password']);q.locator('#login-button').click();expect(q.locator('#status')).to_have_text('نسخه جدید فعال شد و بررسی سلامت موفق بود.',timeout=90000);expect(q.locator('#current')).to_have_text(target_version);expect(q.locator('#selection')).to_be_hidden();expect(q.locator('#return-app')).to_be_visible();shot(q,'migration-complete');check('actual new browser session completes migration and shows verified active version',not errors);ctx.close();b.close()
    final=json.loads((root/'release-state.json').read_text());check('migration exact target persisted with no previous code rollback and journal closed',final['current']==target and final['schema']==target_hash and final['previous'] is None and not (root/'migration-journal.json').exists())
    return {'engine':plan_data['engine'],'archive_sha256':archive_hash,'target_schema':target_hash,'plan_sha256':sha(json.dumps(plan,separators=(',',':')).encode()),'steps':len(steps),'source_commit':commit,'production_authorized':False}
