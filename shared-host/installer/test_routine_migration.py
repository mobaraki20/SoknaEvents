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
    return {'engine':plan_data['engine'],'archive_sha256':archive_hash,'target_schema':target_hash,'plan_sha256':sha(json.dumps(plan,separators=(',',':')).encode()),'steps':len(steps),'source_commit':commit,'production_authorized':False}
