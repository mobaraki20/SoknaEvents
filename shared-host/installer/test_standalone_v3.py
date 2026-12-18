"""Additional v3 assertions for the existing installer acceptance harness.
No external providers, production credentials, or replacement factory.
"""
import hashlib,json,re,urllib.parse,zipfile,io,os
from pathlib import Path

def quote_read_witness(before,after,pending_before,pending_after,rows_before,rows_after):
    """Compare every business field; as_of alone is a read timestamp, not a balance.
    Log exact changed field names, safe numeric values, and digests for other
    fields before assertions. The exact pending response and reservation rows
    must remain unchanged, not merely the displayed totals.
    """
    from datetime import datetime,timedelta
    def digest(x):
        return hashlib.sha256(json.dumps(x,sort_keys=True,separators=(',',':'),ensure_ascii=False).encode()).hexdigest()
    changes={}
    for k in sorted(set(before)|set(after)):
        if k not in before or k not in after or before[k]!=after[k]:
            if k=='as_of' or k in ('finance','online_payments','capacity','available','confirmed_bookings','held_bookings','expired_bookings','cancelled_bookings','confirmed_people','held_people','paid_people','free_people','invited_people','admitted_people','remaining_people','absent_people'):
                changes[k]={'before':before.get(k),'after':after.get(k),'before_present':k in before,'after_present':k in after}
            else:changes[k]={'before_sha256':digest(before.get(k)),'after_sha256':digest(after.get(k)),'before_present':k in before,'after_present':k in after}
    witness={'changed_fields':changes,'as_of_before':before.get('as_of'),'as_of_after':after.get('as_of'),'report_before_sha256':digest(before),'report_after_sha256':digest(after),'pending_before_null':pending_before.get('pending','missing') is None,'pending_after_null':pending_after.get('pending','missing') is None,'pending_equal':pending_before==pending_after,'pending_before_sha256':digest(pending_before),'pending_after_sha256':digest(pending_after),'rows_equal':rows_before==rows_after,'rows_before_sha256':digest(rows_before),'rows_after_sha256':digest(rows_after)}
    print('REG03_QUOTE_READ_WITNESS '+json.dumps(witness,sort_keys=True),flush=True)
    assert 'as_of' in before and 'as_of' in after
    a,b=(datetime.fromisoformat(x['as_of']) for x in (before,after))
    assert a.tzinfo is not None and b.tzinfo is not None and a.utcoffset()==b.utcoffset()==timedelta(0) and b>=a
    assert {k:v for k,v in before.items() if k!='as_of'}=={k:v for k,v in after.items() if k!='as_of'},witness
    assert pending_before['pending'] is None and pending_after['pending'] is None and pending_before==pending_after,witness
    assert rows_before==rows_after,witness
    return set(changes)=={'as_of'}

def exercise(package,inventory,modes,request,fields,tablecount,root,check,port=None):
    p=Path(package);inv=json.loads(Path(inventory).read_text());h=lambda b:hashlib.sha256(b).hexdigest()
    assert h(p.read_bytes())==inv['package_sha256']
    expected_tables=33 if inv.get('schema_profile')=='allocation-crm-v7' else 31
    with zipfile.ZipFile(p) as z:
        files={n:z.read(n) for n in z.namelist()};assert z.testzip() is None
    guard=b'<?php http_response_code(404); exit; __halt_compiler();\n'
    manifest=json.loads(files['setup-package/manifest.php'][len(guard):]);assert manifest['format']=='sokna-setup-zip-v3'
    check('standalone signed manifest binds distinct setup revision',re.fullmatch(r'[a-f0-9]{64}',manifest['setup_revision']) is not None and all(manifest['setup_revision'].encode() in files[n] for n in ('setup.php','setup-engine.php','setup-assets/setup.js')))
    check('standalone signed manifest contains no claim or installation credential', 'claim_sha256' not in manifest and b'SU_CLAIM_HASH' not in files['setup-engine.php'] and b'#claim=' not in files['setup-assets/setup.js'])
    with zipfile.ZipFile(io.BytesIO(files['setup-package/payload.php'][len(guard):])) as z:
        check('v3 code-only payload has no distributed install authority or routing marker',not {'private/install-token.json','private/first-use-claim.json','private/routing-mode.json'}.intersection(z.namelist()))
    if inv.get('schema_profile') in ('allocation-v5','allocation-media-v6','allocation-crm-v7'):
        check('signed standalone schema profile, exact schema hash and table count bound',manifest.get('schema_profile')==inv['schema_profile'] and manifest.get('schema_tables')==expected_tables and manifest.get('schema_sha256')==inv['schema_sha256'])
    for host,prefix,web,db,mode in modes:
        assert mode=='direct'
        endpoint=prefix+'/setup.php'
        api=lambda route:prefix+'/api.php?route='+urllib.parse.quote(route,safe='')
        asset=lambda name:prefix+'/asset.php?name='+name
        ajax={'Accept':'application/json'}
        st,raw,headers=request(host,prefix+'/');check(db+' normal destination opens wizard',st==303 and headers.get('Location')=='setup.php' or st==200 and b'url=setup.php' in raw)
        st,raw,headers=request(host,endpoint);check(db+' ordinary address opens three-step wizard before writes',st==200 and b'data-ready="1"' in raw and b'id="wizard"' in raw and all(x not in raw for x in (b'name="token"',b'name="routing_proof"',b'name="root_proof"',b'id="install-key-file"')) and not root(web).exists() and tablecount(db)==0)
        check(db+' verified assets use exact hash and SRI',all(('?v='+manifest['files'][n]['sha256']).encode() in raw for n in ('setup-assets/setup.js','setup-assets/setup.css','setup-assets/tokens.css')) and raw.count(b'integrity="sha256-')==3 and b'id="setup-client-required"' in raw)
        # Exact signed guide in the new v3 transport (not the historical five-step wizard).
        pv=manifest['product_version'];iv=manifest['installer_version']
        assert pv==inv['product_version'] and iv==inv['installer_version']
        assert ('data-product-version="'+pv+'"').encode() in raw and ('data-installer-version="'+iv+'"').encode() in raw
        gs,guide,gh=request(host,prefix+'/guide.php')
        assert gs==200 and h(files['guide.php'])==manifest['files']['guide.php']['sha256']
        assert ('<bdi>'+pv+'</bdi>').encode() in guide and ('<bdi>'+iv+'</bdi>').encode() in guide
        assert 'سه مرحله نصب'.encode() in guide and 'PHP وب ۶۴ بیتی نسخه 8.3 یا بالاتر'.encode() in guide
        assert b'php_version' in guide and b'host_settings_conflict' in guide and b'database_connection' in guide
        assert b'install-token.txt' not in guide and b'@PRODUCT_VERSION@' not in guide and b'@INSTALLER_VERSION@' not in guide
        check(db+' INS-04 exact v3 guide versions and INS-02 host PHP DB remediation text',True)
        cookieHeader=headers['Set-Cookie'];cookie=cookieHeader.split(';')[0];auth=ajax|{'Cookie':cookie};check(db+' standard browser session cookie protected',all(x in cookieHeader.lower() for x in ('secure','httponly','samesite=strict')) and 'path='+prefix+'/' in cookieHeader.lower())
        data=fields(db);data.pop('token',None);data['mode']='install'
        dbfields={k:v for k,v in data.items() if k not in ('brand','admin_user','admin_password')}|{'mode':'test'}
        st,raw,_=request(host,endpoint,dbfields,extra=ajax);check(db+' request without established session rejected',st==400 and json.loads(raw)['code']=='invalid_request' and not root(web).exists())
        st,raw,_=request(host,endpoint,dbfields,extra=auth|{'Origin':'https://other.invalid'});check(db+' cross origin setup rejected',st==400 and json.loads(raw)['code']=='invalid_request' and not root(web).exists())
        st,raw,_=request(host,endpoint,data,extra=auth);check(db+' install before internal prepare rejected',st==400 and not root(web).exists() and tablecount(db)==0)
        st,raw,_=request(host,endpoint,dbfields|{'db_password':'wrong-disposable-password'},extra=auth);check(db+' wrong database password isolated without routing error',st==400 and json.loads(raw)['code']=='database_connection' and not root(web).exists() and tablecount(db)==0)
        st,raw,_=request(host,endpoint,dbfields,extra=auth);check(db+' ordinary PHP database test without routing proof or private writes',st==200 and json.loads(raw)['ok'] and not root(web).exists() and tablecount(db)==0)
        if db=='sz_v3_root':
            # Exact extracted bytes temporarily replaced in the disposable fixture, then restored.
            js=web/'setup-assets/setup.js';original=js.read_bytes();js.write_bytes(original+b'\n/* stale fixture */')
            try:
                ms,mb,_=request(host,endpoint);check('mixed installer files fail closed before credentials or staging',ms==400 and b'setup_mismatch' in mb and b'id="wizard"' not in mb and b'<script src=' not in mb and not root(web).exists() and tablecount(db)==0)
            finally:js.write_bytes(original)
        if db=='sz_v3_root' and port is not None:
            private=root(web);private.mkdir(mode=0o700);owner=web.stat();os.chown(private,owner.st_uid,owner.st_gid)
            # A recognizable older pre-DDL preparation. Preserve its bytes, not just its name.
            journal={'archive':'a'*64,'web':str(web),'origin':f'https://{host}:{port}','prefix':prefix,'phase':'deploying','open_setup':True}
            marker=json.dumps(journal).encode();(private/'.universal-deploy.json').write_bytes(marker);(private/'.universal.lock').write_bytes(b'')
            for f in private.iterdir():f.chmod(0o600);os.chown(f,owner.st_uid,owner.st_gid)
            st,raw,_=request(host,endpoint,extra={'Cookie':cookie});check('previous pre-DDL preparation offered without mutation',st==200 and b'data-previous-preparation="1"' in raw and (private/'.universal-deploy.json').read_bytes()==marker and tablecount(db)==0)
            st,raw,_=request(host,endpoint,{'mode':'prepare'},extra=auth);check('previous preparation cannot be replaced implicitly',st==400 and json.loads(raw)['code']=='previous_preparation' and (private/'.universal-deploy.json').read_bytes()==marker)
            ddl=private/'.setup-ddl-start';ddl.write_bytes(b'install\n');ddl.chmod(0o600);os.chown(ddl,owner.st_uid,owner.st_gid)
            st,raw,_=request(host,endpoint,dbfields|{'mode':'restart_preparation'},extra=auth);check('previous DDL boundary blocks fresh replacement',st==400 and json.loads(raw)['code']=='private_conflict' and ddl.read_bytes()==b'install\n' and tablecount(db)==0);ddl.unlink()
            st,raw,_=request(host,endpoint,dbfields|{'mode':'restart_preparation','db_password':'wrong-disposable-password'},extra=auth);check('wrong database authority cannot move previous preparation',st==400 and json.loads(raw)['code']=='database_connection' and (private/'.universal-deploy.json').read_bytes()==marker)
            st,raw,_=request(host,endpoint,dbfields|{'mode':'restart_preparation'},extra=auth);assert st==200,(db,st,raw)
            preserved=list(private.parent.glob(private.name+'-preserved-*'));check('explicit fresh preparation preserves exact old journal and creates no tables',len(preserved)==1 and (preserved[0]/'.universal-deploy.json').read_bytes()==marker and tablecount(db)==0)
        else:
            st,raw,_=request(host,endpoint,{'mode':'prepare'},extra=auth);assert st==200,(db,st,raw)
        check(db+' staged signed code outside web root, no DDL',json.loads(raw)['ok'] and tablecount(db)==0 and root(web).exists())
        st,raw,other=request(host,endpoint);otherCookie=other['Set-Cookie'].split(';')[0];assert otherCookie!=cookie
        st,raw,_=request(host,endpoint,data,extra=ajax|{'Cookie':otherCookie});check(db+' unrelated session cannot finish prepared installation',st==400 and json.loads(raw)['code']=='invalid_request' and tablecount(db)==0)
        check(db+' direct legacy install and restore cannot enter DDL early',request(host,prefix+'/install.php',data,extra=auth)[0]==403 and request(host,prefix+'/restore.php',data,extra=auth)[0]==403 and tablecount(db)==0)
        for path in [prefix+'/bootstrap.php',prefix+'/private-location.php',prefix+'/private/config.json',prefix+'/setup-package/payload.php',prefix+'/setup-package/manifest.php',prefix+'/setup-package/manifest-sig.php',prefix+'/setup-engine.php']:
            check(db+' protected '+path,request(host,path)[0] in (403,404))
        check(db+' real prepared UI and unavailable API',request(host,asset('events.html'))[0]==200 and request(host,api('session'))[0]==503)
        st,raw,_=request(host,endpoint,data,extra=auth);assert st==200,(db,st,raw);check(db+f' actual install {expected_tables} tables and no residual install token',json.loads(raw)['installed'] and tablecount(db)==expected_tables and not (root(web)/'install-token.json').exists() and not (root(web)/'first-use-claim.json').exists())
        st,raw,headers=request(host,api('session'));assert st==200;session=json.loads(raw);sess=headers['Set-Cookie'].split(';')[0]
        st,raw,headers=request(host,api('login'),extra={'Cookie':sess,'X-CSRF-Token':session['csrf']},jsonbody={'username':data['admin_user'],'password':data['admin_password']});check(db+' manager login via actual selected transport',st==200 and json.loads(raw)['authenticated'])
        st,raw,_=request(host,api('release'));check(db+' active version matches signed v3 payload',st==200 and json.loads(raw)['product_version']==inv['product_version'])
        check(db+' selected transport persisted and wizard cleaned',not (web/'setup.php').exists() and ((root(web)/'routing-mode.json').exists()==(mode=='direct')) and request(host,prefix+'/install.php')[0]==409)
        gs,retained,_=request(host,prefix+'/guide.php')
        check(db+' INS-04 exact signed v3 guide retained after cleanup',gs==200 and retained==guide)
        check(db+' provider activation remains blocked',request(host,api('customer/session'))[0]==404)
    check('v3 exact archive unchanged',h(p.read_bytes())==inv['package_sha256'])
    return {'package_sha256':inv['package_sha256'],'source_commit':inv['source_commit'],'destinations':[m[3] for m in modes],'production_authorized':False}

def restore_exercise(target,request,fields,tablecount,root,check,backup,password,expected_tables=31):
    assert expected_tables in (31,33)
    host,prefix,web,db,mode=target
    assert mode=='direct'
    endpoint=prefix+'/setup.php';ajax={'Accept':'application/json'}
    st,raw,headers=request(host,endpoint);assert st==200 and b'data-ready="1"' in raw
    auth=ajax|{'Cookie':headers['Set-Cookie'].split(';')[0]}
    data=fields(db);data.pop('token',None)
    st,raw,_=request(host,endpoint,{'mode':'prepare'},extra=auth);assert st==200 and json.loads(raw)['ok']
    check('open setup restore cannot start before authorized restore phase',request(host,prefix+'/restore.php')[0]==403 and tablecount(db)==0)
    st,raw,headers=request(host,endpoint,{'mode':'restore'},extra=auth);assert st==303 and headers['Location']==prefix+'/restore.php'
    st,raw,_=request(host,prefix+'/restore.php');check('open setup independent restore has no install key field',st==200 and b'name="token"' not in raw)
    params={k:data[k] for k in ('db_host','db_port','db_name','db_user','db_password')};params['backup_password']=password
    st,raw,_=request(host,prefix+'/restore.php',params,extra=auth,files={'archive':('fixture.skb',backup)})
    check(f'open setup signed encrypted backup restores {expected_tables} tables without install credential',st==200 and b'id="restored"' in raw and tablecount(db)==expected_tables and not (root(web)/'install-token.json').exists())
    check('successful restore presents required setup finalization as primary action',b'class="rescue-button" href="setup.php"' in raw and b'name="db_password"' not in raw)
    st,raw,headers=request(host,prefix+'/setup.php');check('open setup restored destination finalizes and closes installation',st==303 and headers.get('Location')=='asset.php?name=events.html' and request(host,prefix+'/install.php')[0]==409 and request(host,prefix+'/api.php?route=session')[0]==200)
    return True

def browser_exercise(port,fields,modes,check,evidence=None,admission_fixture=None,routine_package=None):
    import os
    from playwright.sync_api import sync_playwright,expect
    with sync_playwright() as p:
        opts={'args':['--no-sandbox','--no-proxy-server','--host-resolver-rules=MAP *.qa.invalid 127.0.0.1, EXCLUDE localhost'],'headless':True}
        if os.getenv('SOKNA_CHROMIUM'):opts['executable_path']=os.environ['SOKNA_CHROMIUM']
        browser=p.chromium.launch(**opts)
        try:
            for host,prefix,db,mode,width in modes:
                ctx=browser.new_context(ignore_https_errors=True,viewport={'width':width,'height':900});page=ctx.new_page();page.set_default_timeout(25000);errors=[];page.on('pageerror',lambda e:errors.append(str(e)))
                url=f'https://{host}:{port}{prefix}/'
                # Simulate a proxy/browser serving old script bytes under the current URL.
                if db in ('sz_v3_browser_direct','sz_ls_browser'):
                    stale='**/setup-assets/setup.js?*';page.route(stale,lambda route:route.fulfill(status=200,content_type='application/javascript',body='document.body.dataset.staleScriptExecuted="yes";'))
                    page.goto(url,wait_until='load');expect(page.locator('#wizard')).to_be_hidden();expect(page.locator('#setup-client-required')).to_be_visible();expect(page.locator('body')).not_to_have_attribute('data-stale-script-executed','yes');check(db+' cached mismatched JS rejected by browser integrity before credentials',True);page.unroute(stale)
                page.goto(url,wait_until='domcontentloaded');expect(page.locator('body')).to_have_attribute('data-ready','1');assert not urllib.parse.urlsplit(page.url).fragment and not urllib.parse.urlsplit(page.url).query
                expect(page.locator('[data-step="2"]')).to_be_visible();expect(page.locator('#step-progress')).to_have_attribute('max','3');expect(page.locator('#setup-client-required')).to_have_count(0)
                check(db+' browser starts at database with three visible stages',page.locator('#step-counter').inner_text()=='مرحله ۱ از ۳' and page.locator('#steps li').count()==3)
                check(db+' browser automatic routing and no extra file/key input',page.locator('[name=token],#install-key-file,[name=routing_proof],[name=root_proof]').count()==0)
                cfg=fields(db)|{'admin_password':'abcdefgh'}
                if evidence is not None:evidence.mkdir(parents=True,exist_ok=True);page.screenshot(path=str(evidence/(db+'-database.png')))
                for name in ['db_host','db_port','db_name','db_user','db_password']:page.locator(f'[name="{name}"]').fill(cfg[name])
                # Actual wrong password, correction, and retry against this disposable v3 database.
                page.locator('[name=db_password]').fill('wrong-disposable-password')
                page.locator('#db-test').click()
                expect(page.locator('#db-result')).to_have_class('notice error')
                expect(page.locator('#client-error')).to_be_visible();expect(page.locator('#client-code')).to_have_text('database_connection')
                expect(page.locator('#db-result')).to_contain_text('دیتابیس')
                expect(page.locator('[data-step="2"]')).to_be_visible()
                assert 'wrong-disposable-password' not in page.locator('#client-error').inner_text()
                if evidence is not None:page.screenshot(path=str(evidence/(db+'-v3-db-error.png')),animations='disabled')
                page.locator('[name=db_password]').fill(cfg['db_password'])
                expect(page.locator('#client-error')).to_be_hidden()
                expect(page.locator('#db-result')).to_contain_text('آزمون اتصال را دوباره انجام دهید')
                for name in ['db_host','db_port','db_name','db_user']:expect(page.locator(f'[name="{name}"]')).to_have_value(cfg[name])
                if db=='sz_v3_browser_direct':
                    # Reuse the installed acceptance harness's loopback relay pattern.
                    # One real POST; delay only delivery of its unmodified response.
                    import time
                    held=[]; observed=[]
                    def setup_test_url(value):
                        return urllib.parse.urlsplit(value).path.endswith('/setup.php')
                    def hold_db_response(route):
                        req=route.request;u=urllib.parse.urlsplit(req.url)
                        if req.method!='POST' or urllib.parse.parse_qs(req.post_data or '').get('mode')!=['test']:
                            route.continue_();return
                        assert u.scheme=='https' and u.hostname.endswith('.qa.invalid') and u.port
                        observed.append(True);assert len(observed)==1
                        headers=req.all_headers();headers['host']=u.netloc
                        dst=urllib.parse.urlunsplit(('https','127.0.0.1:'+str(u.port),u.path,u.query,''))
                        response=route.fetch(url=dst,headers=headers,max_redirects=0,timeout=20000)
                        held.append((route,response))
                    page.route(setup_test_url,hold_db_response)
                    try:
                        with page.expect_request(lambda req:req.method=='POST' and setup_test_url(req.url) and urllib.parse.parse_qs(req.post_data or '').get('mode')==['test']):
                            page.locator('#db-test').click()
                        deadline=time.monotonic()+25
                        while not held and time.monotonic()<deadline:page.wait_for_timeout(50)
                        assert len(held)==1 and len(observed)==1, 'DB test request observed without exactly one held upstream response'
                        route,response=held[0]
                        assert response.status==200 and response.json()['ok'] is True
                        expect(page.locator('#db-test')).to_be_disabled()
                        page.locator('[name=db_password]').fill('wrong-after-response')
                        expect(page.locator('#db-result')).to_contain_text('آزمون اتصال را دوباره انجام دهید')
                        route.fulfill(response=response)
                    finally:
                        page.unroute(setup_test_url,hold_db_response)
                    expect(page.locator('#db-test')).to_be_enabled()
                    expect(page.locator('#db-result')).to_have_class('notice subtle')
                    expect(page.locator('#db-result')).to_contain_text('آزمون اتصال را دوباره انجام دهید')
                    expect(page.locator('[data-step="2"]')).to_be_visible()
                    page.locator('[name=db_password]').fill(cfg['db_password'])
                    check(db+' INS-02 stale actual DB response cannot validate edited fields',True)
                page.locator('#db-test').click();expect(page.locator('#db-result')).to_have_class('notice success')
                expect(page.locator('#client-error')).to_be_hidden()
                if evidence is not None:page.screenshot(path=str(evidence/(db+'-v3-db-retry.png')),animations='disabled')
                check(db+' INS-02 actual DB error correction preserves fields and succeeds on explicit retry',True)
                page.locator('#next').click()
                for name in ['brand','admin_user','admin_password']:page.locator(f'[name="{name}"]').fill(cfg[name])
                page.locator('[name=admin_password]').fill('1234567');page.locator('#next').click();expect(page.locator('[data-step="3"]')).to_be_visible();page.locator('[name=admin_password]').fill(cfg['admin_password']);page.locator('#next').click();check(db+' seven rejected eight plain characters accepted',True);page.locator('#install-submit').click();expect(page.locator('#enter')).to_be_visible(timeout=60000);
                if evidence is not None:page.screenshot(path=str(evidence/(db+'-installed.png')))
                # A bookmarked former installation entry must now lead to the installed product.
                legacy=ctx.new_page()
                try:
                    legacy.goto(url+'index.php',wait_until='domcontentloaded')
                    expect(legacy.locator('#manage-entry')).to_be_visible()
                    expect(legacy.locator('#wizard')).to_have_count(0)
                    legacy.locator('#manage-entry').click();expect(legacy.locator('#login')).to_be_visible()
                    check(db+' INS-04 former index entry leads to installed manager login, not wizard',True)
                finally:legacy.close()
                page.locator('#enter').click();expect(page.locator('#login')).to_be_visible()
                # First visit after a real empty installation: no inferred pending operation or management controls.
                def clean_login():
                    expect(page.locator('#login')).to_be_visible();expect(page.locator('#event-statusbar')).to_be_hidden();expect(page.locator('#refresh')).to_be_hidden();expect(page.locator('#event-pending')).to_be_hidden();expect(page.locator('#login-note')).to_be_hidden();expect(page.locator('#session-status')).to_be_hidden();expect(page.locator('#note')).to_be_empty();expect(page.locator('#new')).to_be_disabled()
                def login(password):
                    page.locator('#username').fill(cfg['admin_user']);page.locator('#password').fill(password);page.locator('#login button').click()
                def route_is(value,name):
                    parsed=urllib.parse.urlsplit(value);return urllib.parse.parse_qs(parsed.query).get('route')==[name] or parsed.path.endswith('/api/'+name)
                clean_login();check(db+' first installed login has no false receipt warning or refresh action',True)
                # Validate the installed login fields, not just the presence of the login form.
                def login_geometry(q,screen):
                    original=q.viewport_size
                    for vw in (390,1440):
                        q.set_viewport_size({'width':vw,'height':900})
                        expect(q.locator('#login .field #username')).to_be_visible()
                        expect(q.locator('#login .field #password')).to_be_visible()
                        g=q.evaluate("""()=>{const f=document.querySelector('#login'),a=document.querySelector('#username'),b=document.querySelector('#password'),r=f.getBoundingClientRect(),x=a.getBoundingClientRect(),y=b.getBoundingClientRect();return {width:innerWidth,scroll:document.documentElement.scrollWidth,form:[r.left,r.right],a:[x.left,x.right,x.width,x.height],b:[y.left,y.right,y.width,y.height],sameStyle:getComputedStyle(a).borderRadius===getComputedStyle(b).borderRadius}}""")
                        check(db+' '+screen+' login aligned and contained '+str(vw),g['scroll']<=vw+1 and g['sameStyle'] and abs(g['a'][0]-g['b'][0])<=1 and abs(g['a'][2]-g['b'][2])<=1 and min(g['a'][3],g['b'][3])>=44 and all(v[0]>=g['form'][0]-1 and v[1]<=g['form'][1]+1 for v in (g['a'],g['b'])))
                        if evidence is not None:q.screenshot(path=str(evidence/(db+'-'+screen+'-login-aligned-'+str(vw)+'.png')))
                    q.set_viewport_size(original)
                login_geometry(page,'events')
                if evidence is not None:page.screenshot(path=str(evidence/(db+'-first-login.png')))
                # Independent registration entry, same installed product, no session yet.
                registration_page=ctx.new_page();registration_page.goto(url+'asset.php?name=registration.html');expect(registration_page.locator('#login')).to_be_visible();expect(registration_page.locator('#registration-pagehead')).to_be_hidden();expect(registration_page.locator('#refresh')).to_be_hidden();expect(registration_page.locator('#pending-review')).to_be_hidden();expect(registration_page.locator('#note')).to_be_hidden();expect(registration_page.locator('#login-note')).to_be_hidden();check(db+' registration anonymous entry without global feedback or receipt action',True)
                if evidence is not None:registration_page.screenshot(path=str(evidence/(db+'-registration-login.png')))
                login_geometry(registration_page,'registration')
                registration_page.close()
                for screen in ('reports','users','staff'):
                    anonymous_page=ctx.new_page();anonymous_page.goto(url+'asset.php?name='+screen+'.html');expect(anonymous_page.locator('#login')).to_be_visible();expect(anonymous_page.locator('#'+screen+'-pagehead')).to_be_hidden();expect(anonymous_page.locator('#work')).to_be_hidden();expect(anonymous_page.locator('#login-note')).to_be_hidden();expect(anonymous_page.locator('#status' if screen=='staff' else '#note')).to_be_hidden();expect(anonymous_page.locator('#retry' if screen=='staff' else '#session-retry')).to_be_hidden();check(db+' '+screen+' anonymous entry without operational status or refresh',True)
                    if evidence is not None:anonymous_page.screenshot(path=str(evidence/(db+'-'+screen+'-login.png')))
                    if screen=='reports':login_geometry(anonymous_page,screen)
                    anonymous_page.close()
                # The direct fixture also runs routine reauthentication and two migration logins.
                # Five attempts per account per five minutes is a real security limit, not a test setting.
                # Independent rewrite and native LiteSpeed installations exercise all extra login transitions.
                authentication_regression=db!='sz_v3_browser_direct'
                if authentication_regression:
                    login('invalid-synthetic-password');expect(page.locator('#login-note')).to_be_visible();expect(page.locator('#login-note')).not_to_be_empty();expect(page.locator('#event-statusbar')).to_be_hidden();expect(page.locator('#event-pending')).to_be_hidden();expect(page.locator('#password')).to_have_value('');check(db+' failed login has only contextual feedback',True)
                login(cfg['admin_password']);expect(page.locator('body')).to_have_class(re.compile(r'\bproduct-auth\b'));expect(page.locator('#new')).to_be_enabled();expect(page.locator('#event-pending')).to_be_hidden();expect(page.locator('#note')).to_be_hidden();expect(page.locator('#refresh')).to_be_hidden();check(db+' authenticated empty installation validates absence of pending request and has no generic refresh action',True)
                # Force only the read to fail; real server state and all mutations remain untouched.
                pending_route=lambda value:route_is(value,'manage/pending')
                page.route(pending_route,lambda route:route.fulfill(status=200,content_type='application/json',body='{"pending":{"key":"invalid"},"restricted":false}'));page.reload();expect(page.locator('#event-pending')).to_be_visible();expect(page.locator('#event-pending-title')).to_have_text('بررسی وضعیت درخواست‌ها');expect(page.locator('#new')).to_be_disabled();expect(page.locator('#event-pending-reference')).to_be_hidden();expect(page.locator('#event-pending-fence')).to_be_disabled();expect(page.locator('#event-pending-check')).to_have_text('بازخوانی وضعیت درخواست‌ها')
                if evidence is not None:page.screenshot(path=str(evidence/(db+'-pending-unverified.png')))
                if page.viewport_size['width']<1024:page.locator('.shell-toggle').click()
                page.locator('.product-nav-link[aria-label="گزارش‌ها"]').click();expect(page.locator('.shell-navigation-message')).to_contain_text('درخواست قبلی');expect(page.locator('#event-pending')).to_be_visible();check(db+' G01 unresolved management request prevents destructive navigation',True)
                page.unroute(pending_route);page.locator('#event-pending-check').click();expect(page.locator('#event-pending')).to_be_hidden();expect(page.locator('#new')).to_be_enabled();expect(page.locator('#note')).to_be_hidden();check(db+' invalid pending read fails closed and recovers without inferred receipt',True)
                session_route=lambda value:route_is(value,'session')
                page.route(session_route,lambda route:route.abort('failed'));page.reload();expect(page.locator('#session-retry')).to_be_visible();expect(page.locator('#work')).to_be_hidden();expect(page.locator('#new')).to_be_disabled();expect(page.locator('#event-statusbar')).to_be_hidden();page.unroute(session_route);page.locator('#session-retry').click();expect(page.locator('#new')).to_be_enabled();expect(page.locator('#session-status')).to_be_hidden();check(db+' session transport failure hides protected workspace and supports read-only recovery',True)
                if authentication_regression:
                    manager_url=page.url;other=ctx.new_page();screen='brand.html' if db=='sz_v3_browser_rewrite' else 'maintenance.html';other.goto(url+'asset.php?name='+screen);expect(other.locator('#brand-form' if screen=='brand.html' else '#offsite-panel')).to_be_visible();other.wait_for_function("window.SoknaPage.current().state()==='ready'");other.locator('#shell-extra-logout').click();expect(other.locator('#login')).to_be_visible();expect(other.locator('.product-sidebar')).to_be_hidden();other.close();page.reload();clean_login();login(cfg['admin_password']);expect(page.locator('#new')).to_be_enabled();check(db+' second tab logout from '+screen+' clears session and clean re-login succeeds',True)
                    page.locator('#logout').click();clean_login();login(cfg['admin_password']);expect(page.locator('#new')).to_be_enabled();expect(page.locator('#note')).to_be_hidden();check(db+' logout and re-login do not leave previous messages',True)
                if evidence is not None:page.screenshot(path=str(evidence/(db+'-manager.png')))
                check(db+' browser actual login after automatic selection',not errors and page.locator('body').is_visible());eux_browser(page,ctx,url,db,check,evidence,cfg,admission_fixture);check(db+' E-UX browser no JS errors',not errors)
                if routine_package is not None:
                    from test_routine_browser import routine_browser
                    routine_browser(page,ctx,url,db,check,evidence,cfg,routine_package)
                    independent_browser(ctx,url,db,check,evidence)
                ctx.close()
        finally:browser.close()

def g01_navigation(ctx,url,db,check,evidence,eid):
    """Installed-product navigation, using the existing authenticated synthetic fixture."""
    from playwright.sync_api import expect
    p=ctx.new_page();errors=[];p.on('pageerror',lambda e:errors.append(str(e)))
    g01_trace=[];g01_sessions=[]
    def trace_session(req):
        # Only capability booleans and HTTP status; no cookies, CSRF, username or body logging.
        u=urllib.parse.urlsplit(req.url);route=urllib.parse.parse_qs(u.query).get('route',[''])[0]
        if req.method!='GET' or not(route=='session' or u.path.endswith('/api/session')):return
        res=req.response()
        if res is None:return
        safe={'http_status':res.status,'route_mode':'direct' if route else 'rewrite'}
        try:
            v=res.json()
            for k in ('authenticated','nav_events','nav_registration','nav_admission','nav_reports','staff_admin','brand_settings','maintenance'):
                safe[k]=v.get(k) if isinstance(v.get(k),bool) else None
        except Exception:safe['invalid_json']=True
        g01_sessions.append(safe)
    p.on('requestfinished',trace_session)
    def snapshot(label):
        state=p.evaluate("""()=>{const side=document.querySelector('.product-sidebar'),toggle=document.querySelector('.shell-toggle'),a=document.querySelector('.product-nav-link[aria-label="ثبت‌نام‌ها"]');return {width:innerWidth,narrow:matchMedia('(max-width:1023px)').matches,auth:document.body.classList.contains('product-auth'),drawer_open:document.body.classList.contains('product-menu-open'),checking:document.body.classList.contains('product-session-check'),switching:document.body.classList.contains('product-switching'),expanded:toggle?.getAttribute('aria-expanded'),toggle_hidden:toggle?.hidden,sidebar_hidden:side?.hidden,sidebar_inert:side?.inert,sidebar_visibility:side&&getComputedStyle(side).visibility,registration_hidden:a?.hidden,registration_visibility:a&&getComputedStyle(a).visibility,registration_display:a&&getComputedStyle(a).display,guard:window.SoknaPage?.current()?.state(),active:document.querySelector('.product-nav-link[aria-current=page]')?.getAttribute('aria-label')};}""")
        g01_trace.append({'event':label,'state':state})
    p.goto(url+'asset.php?name=events.html&manage=1');expect(p.locator('#new')).to_be_enabled();expect(p.locator('#work')).to_be_visible()
    p.evaluate("window.__g01={side:document.querySelector('.product-sidebar'),head:document.querySelector('.topbar'),origin:performance.timeOrigin}")
    requests=[]
    def record(r):
        u=urllib.parse.urlsplit(r.url);route=urllib.parse.parse_qs(u.query).get('route',[''])[0]
        if r.method=='GET' and (route=='session' or u.path.endswith('/api/session')):requests.append('session')
    p.on('request',record)
    def ready(name,selector):
        expect(p.locator('.product-nav-link[aria-current="page"]')).to_have_attribute('aria-label',name)
        expect(p.locator(selector)).to_be_visible()
        p.wait_for_function("!document.querySelector('main').inert && window.SoknaPage.current().state()==='ready'")
        check(db+' G01 same document '+name,p.evaluate("window.__g01.side===document.querySelector('.product-sidebar')&&window.__g01.head===document.querySelector('.topbar')&&window.__g01.origin===performance.timeOrigin&&document.querySelectorAll('.product-nav-link[aria-current=page]').length===1"))
        check(db+' G01 viewport '+name,p.evaluate("document.documentElement.dir==='rtl'&&document.documentElement.scrollWidth<=innerWidth+1"))
        expect(p.locator('.shell-theme')).to_have_count(1);expect(p.locator('.topbar button:visible').filter(has_text=re.compile('^خروج$'))).to_have_count(1)
        check(db+' G01 page referrer policy '+name,p.locator('meta[name=referrer]').get_attribute('content')==('same-origin' if name=='نگهداری' else 'no-referrer'))
    def link(name):
        snapshot('before-link:'+name)
        if p.viewport_size['width']<1024 and p.locator('.shell-toggle').get_attribute('aria-expanded')!='true':p.locator('.shell-toggle').click()
        a=p.locator('.product-nav-link[aria-label="'+name+'"]')
        try:expect(a).to_be_visible()
        except AssertionError:
            snapshot('visibility-failure:'+name)
            diagnostic={'events':g01_trace,'session_responses':g01_sessions}
            print(db+' G01 visibility diagnostic '+json.dumps(diagnostic,ensure_ascii=False),flush=True)
            if evidence is not None:
                (evidence/(db+'-g01-visibility-diagnostic.json')).write_text(json.dumps(diagnostic,ensure_ascii=False,indent=2))
                p.screenshot(path=str(evidence/(db+'-g01-visibility-failure.png')),animations='disabled')
            raise
        return a
    def go(name,selector):
        before=len(requests);link(name).click();ready(name,selector);check(db+' G01 fresh destination session '+name,len(requests)>before)
    pages=[('ثبت‌نام‌ها','#work'),('پذیرش','#work'),('گزارش‌ها','#work'),('کاربران و دسترسی','#work'),('هویت سامانه','#brand-form'),('نگهداری','#offsite-panel'),('رویدادها','#work')]
    for width,height in [(390,844),(1440,1000)]:
        p.set_viewport_size({'width':width,'height':height});snapshot('viewport:'+str(width))
        # Synchronize to the actual post-resize contract before attempting navigation.
        # No retry of a failed assertion; diagnose a non-converging state separately.
        if width<1024:
            expect(p.locator('.shell-toggle')).to_have_attribute('aria-expanded','false')
            p.wait_for_function("matchMedia('(max-width:1023px)').matches && !document.body.classList.contains('product-menu-open') && document.querySelector('.product-sidebar').inert")
        else:
            p.wait_for_function("!matchMedia('(max-width:1023px)').matches && !document.querySelector('.product-sidebar').inert")
        snapshot('viewport-ready:'+str(width))
        for n,(name,selector) in enumerate(pages):
            go(name,selector)
            if evidence is not None:p.screenshot(path=str(evidence/(db+'-g01-'+str(width)+'-'+str(n)+'.png')),full_page=True,animations='disabled')
        link('گزارش‌ها')
        if evidence is not None:p.screenshot(path=str(evidence/(db+'-g01-'+str(width)+'-menu.png')),animations='disabled')
        if width<1024:
            expect(p.locator('.product-sidebar')).to_have_attribute('aria-modal','true');expect(p.locator('.product-nav-link[aria-current=page]')).to_be_focused();check(db+' G01 drawer isolates background',p.evaluate("document.querySelector('main').inert&&document.querySelector('.topbar').inert&&document.querySelector('.skip-link').inert"))
            p.locator('.shell-menu-close').focus();p.keyboard.press('Shift+Tab');expect(p.locator('.product-nav-link:not([hidden])').last).to_be_focused();p.keyboard.press('Tab');expect(p.locator('.shell-menu-close')).to_be_focused();p.keyboard.press('Escape');expect(p.locator('.shell-toggle')).to_be_focused();expect(p.locator('.shell-toggle')).to_have_attribute('aria-expanded','false');check(db+' G01 drawer focus wraps and Escape restores trigger',p.evaluate("!document.querySelector('main').inert&&!document.querySelector('.topbar').inert"))
            p.locator('.shell-toggle').click();p.locator('.shell-menu-close').click();expect(p.locator('.shell-toggle')).to_be_focused()
    # Late-generated internal links must take the same signed-page lifecycle in direct mode.
    p.locator('#search').fill('آزمایش ناوبری');p.locator('#overview > summary').click()
    old_overview=p.locator('#overview').evaluate('e=>e.open')
    p.evaluate("""()=>{const a=document.createElement('a');a.id='qa-late-internal';a.href='reports.html';a.textContent='پیوند آزمایشی گزارش';document.querySelector('#work').prepend(a)}""")
    p.locator('#qa-late-internal').click();ready('گزارش‌ها','#work')
    p.evaluate('history.back()');ready('رویدادها','#work');expect(p.locator('#search')).to_have_value('آزمایش ناوبری')
    check(db+' G01 late link and safe view state retained',p.locator('#overview').evaluate('e=>e.open')==old_overview and p.evaluate("performance.getEntriesByType('navigation').length===1"))
    p.locator('#event-clear-filters').click()
    # Unsaved event changes: reject navigation, retain input; explicitly discard and leave.
    p.locator('#new').click();p.locator('#title').fill('پیش‌نویس آزمایشی ناوبری')
    p.once('dialog',lambda d:d.dismiss());link('گزارش‌ها').click();expect(p.locator('#title')).to_have_value('پیش‌نویس آزمایشی ناوبری');ready_name=p.locator('.product-nav-link[aria-current="page"]').get_attribute('aria-label');check(db+' G01 draft cancellation preserves input',ready_name=='رویدادها')
    p.once('dialog',lambda d:d.accept());go('گزارش‌ها','#work')
    p.evaluate('history.back()');ready('رویدادها','#work');expect(p.locator('#editor')).to_be_hidden()
    p.evaluate('history.forward()');ready('گزارش‌ها','#work')
    # One shared theme button and preferences retained across controller changes.
    theme=p.locator('.shell-theme');theme.click();mode=p.locator('html').get_attribute('data-theme');go('هویت سامانه','#brand-form');expect(p.locator('html')).to_have_attribute('data-theme',mode)
    # Foreground retry is read-only and keeps the same actor's draft; no inferred logout.
    p.bring_to_front();p.locator('#brand-name').fill('پیش‌نویس هنگام قطع ارتباط');p.locator('#brand-name').focus()
    session_route=lambda value:urllib.parse.parse_qs(urllib.parse.urlsplit(value).query).get('route')==['session'] or urllib.parse.urlsplit(value).path.endswith('/api/session')
    p.route(session_route,lambda route:route.abort('failed'));p.evaluate("document.dispatchEvent(new Event('visibilitychange'))");expect(p.locator('#shell-session-retry')).to_be_visible();expect(p.locator('#shell-session-retry')).to_be_focused();expect(p.locator('#brand-form')).to_be_hidden();check(db+' G01 foreground failure shields protected draft',p.locator('#brand-name').input_value()=='پیش‌نویس هنگام قطع ارتباط')
    if evidence is not None:p.screenshot(path=str(evidence/(db+'-g01-session-unavailable.png')),animations='disabled')
    p.unroute(session_route);p.locator('#shell-session-retry').click();expect(p.locator('#shell-session-check')).to_be_hidden();expect(p.locator('#brand-name')).to_have_value('پیش‌نویس هنگام قطع ارتباط');expect(p.locator('#brand-name')).to_be_focused();check(db+' G01 same-session read retry preserves draft and focus',True)
    p.once('dialog',lambda d:d.accept());p.locator('#brand-reload').click();p.wait_for_function("window.SoknaPage.current().state()==='ready'");go('گزارش‌ها','#work')
    # Aborted destination fetch cannot replace the old page, history or shell.
    target=link('کاربران و دسترسی').get_attribute('href');target=urllib.parse.urljoin(p.url,target)
    p.route(target,lambda route:route.abort())
    for width,height in [(1440,1000),(390,844)]:
        p.set_viewport_size({'width':width,'height':height});p.wait_for_function("!document.body.classList.contains('product-menu-open') && document.querySelector('.product-sidebar').inert===matchMedia('(max-width:1023px)').matches")
        old_url=p.url;p.evaluate("window.__g01.oldMain=document.querySelector('main')")
        link('کاربران و دسترسی').click();expect(p.locator('.shell-navigation-message')).to_be_visible();ready('گزارش‌ها','#work')
        focus=p.locator('.shell-toggle') if width<1024 else p.locator('.product-nav-link[aria-label="کاربران و دسترسی"]');expect(focus).to_be_focused()
        check(db+' G01 failed route retains same context and keyboard retry '+str(width),p.url==old_url and p.evaluate("window.__g01.oldMain===document.querySelector('main')"))
        if evidence is not None:p.screenshot(path=str(evidence/(db+'-g01-route-failed-'+str(width)+'.png')),animations='disabled')
    p.unroute(target);go('کاربران و دسترسی','#work');p.set_viewport_size({'width':1440,'height':1000});p.wait_for_function("!matchMedia('(max-width:1023px)').matches&&!document.querySelector('.product-sidebar').inert")
    # Camera resource is really acquired from a test canvas and released on exit.
    go('پذیرش','#work');p.evaluate("""()=>{const c=document.createElement('canvas');c.width=640;c.height=480;const g=c.getContext('2d');g.fillRect(0,0,640,480);const stream=c.captureStream(10);window.__g01Track=stream.getVideoTracks()[0];Object.defineProperty(navigator.mediaDevices,'getUserMedia',{value:async()=>stream,configurable:true});}""")
    p.locator('#camera').click();expect(p.locator('#camera-video')).to_be_visible();go('رویدادها','#work');check(db+' G01 camera track released',p.evaluate("window.__g01Track.readyState==='ended'&& !document.getElementById('camera-video')"))
    # All previous assertions use the same DOM shell, not a document reload.
    check(db+' G01 no JavaScript page errors',not errors)
    # These are the remaining common-shell controls, not a second navigation suite.
    skip=p.locator('.skip-link');expect(skip).to_have_attribute('href','#main-content');before_skip=p.url
    skip.focus();expect(skip).to_be_focused();p.keyboard.press('Enter');expect(p.locator('#main-content')).to_be_focused()
    check(db+' G01 skip link activation reaches main without changing route',p.url==before_skip)
    if db=='sz_v3_browser_direct':
        toggle=p.locator('.shell-toggle');initial_compact=p.evaluate("document.body.classList.contains('product-compact')")
        if not initial_compact:toggle.click()
        expect(toggle).to_have_attribute('aria-expanded','false');expect(p.locator('.side-bottom')).to_be_hidden()
        theme=p.locator('.shell-theme')
        for _ in range(3):
            if theme.get_attribute('title')=='پوسته: تاریک':break
            theme.click()
        expect(theme).to_have_attribute('title','پوسته: تاریک');expect(p.locator('html')).to_have_attribute('data-theme','dark')
        p.reload();expect(p.locator('#work')).to_be_visible();p.wait_for_function("window.SoknaPage.current().state()==='ready'")
        expect(toggle).to_have_attribute('aria-expanded','false');expect(p.locator('html')).to_have_attribute('data-theme','dark');expect(theme).to_have_attribute('title','پوسته: تاریک')
        check(db+' G01 desktop compact menu and explicit theme survive reload',p.evaluate("document.body.classList.contains('product-compact')"))
        p.set_viewport_size({'width':390,'height':480});p.wait_for_function("matchMedia('(max-width:1023px)').matches && document.querySelector('.product-sidebar').inert")
        toggle.click();expect(p.locator('.product-sidebar')).to_have_attribute('aria-modal','true');expect(p.locator('.product-nav-link[aria-current=page]')).to_be_focused()
        expect(p.locator('.product-nav-link[aria-current=page] .nav-label')).to_be_visible();expect(p.locator('.nav-group').first).to_be_visible();expect(p.locator('.side-brand-text')).to_be_visible();expect(p.locator('.side-bottom')).to_be_visible()
        p.locator('.side-bottom').scroll_into_view_if_needed();expect(p.locator('.side-bottom')).to_be_in_viewport();expect(p.locator('.side-bottom bdi')).not_to_have_text('')
        if evidence is not None:p.screenshot(path=str(evidence/(db+'-g01-compact-short-mobile.png')),animations='disabled')
        p.locator('.shell-scrim').click(position={'x':10,'y':230});expect(toggle).to_be_focused();expect(toggle).to_have_attribute('aria-expanded','false');expect(p.locator('.shell-scrim')).to_be_hidden()
        check(db+' G01 compact preference does not hide mobile menu labels groups or version; backdrop restores focus',p.evaluate("!document.querySelector('main').inert&&document.querySelector('.product-sidebar').inert&&document.documentElement.scrollWidth<=innerWidth+1"))
        p.set_viewport_size({'width':1440,'height':1000});p.wait_for_function("!matchMedia('(max-width:1023px)').matches&&!document.querySelector('.product-sidebar').inert");expect(toggle).to_have_attribute('aria-expanded','false')
        if not initial_compact:toggle.click()
        # Restore system theme via the visible control, not by manipulating storage.
        for _ in range(3):
            if theme.get_attribute('title')=='پوسته: تنظیم دستگاه':break
            theme.click()
        expect(theme).to_have_attribute('title','پوسته: تنظیم دستگاه');check(db+' G01 shared controls no JavaScript errors after reload',not errors)
    p.close()


def eux_browser(page,ctx,url,db,check,evidence,cfg,admission_fixture=None):
    """Real browser against installed synthetic product. A canvas video stream carries a real product QR through jsQR, not a physical camera. No real services or owner data."""
    from playwright.sync_api import expect
    import uuid
    def asset(name,**query):return url+'asset.php?'+urllib.parse.urlencode({'name':name,**query})
    def shot(name):
        page.evaluate("async()=>{if(document.activeElement instanceof HTMLElement)document.activeElement.blur();window.scrollTo(0,0);await document.fonts.ready;}")
        g=page.evaluate('({width:innerWidth,scroll:document.documentElement.scrollWidth,dir:document.documentElement.dir})')
        check(db+' '+name+' RTL without page overflow',g['dir']=='rtl' and g['scroll']<=g['width']+1)
        if evidence is not None:page.screenshot(path=str(evidence/(db+'-eux-'+name+'.png')),full_page=True,animations='disabled')
        if page.viewport_size['width']<600:
            original=page.viewport_size
            page.set_viewport_size({'width':768,'height':1024})
            page.evaluate("async()=>{await document.fonts.ready;await new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)));}")
            g=page.evaluate('({width:innerWidth,scroll:document.documentElement.scrollWidth})')
            check(db+' '+name+' tablet viewport without page overflow',g['scroll']<=g['width']+1)
            if evidence is not None:page.screenshot(path=str(evidence/(db+'-eux-tablet-'+name+'.png')),full_page=True,animations='disabled')
            page.set_viewport_size(original)
    def relay_read(relay,request):
        # Use the same disposable browser context and browser DNS, not Route.fetch's Node resolver.
        # This is a read of the existing same-origin authorized API, not a bypass of authorization.
        assert request.method=='POST'
        headers={k:v for k,v in request.all_headers().items() if k.lower() in ('content-type','x-csrf-token','x-sokna-ui-release')}
        result=relay.evaluate("""async ({url,headers,body})=>{if(new URL(url).origin!==location.origin)throw Error('wrong origin');const r=await fetch(url,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',headers,body});return {status:r.status,body:await r.json()};}""",{'url':request.url,'headers':headers,'body':request.post_data})
        assert result['status']==200
        return result['body']
    def report_exports(p,financial):
        reads=[]
        def actual_print_pdf(kind):
            # Real Chromium print pipeline, using the authorized snapshot created
            # by the actual UI above. Only the OS print dialog is suppressed.
            p.emulate_media(media='print')
            try:
                expect(p.locator('#report-print-snapshot')).to_be_visible()
                expect(p.locator('body > main')).to_be_hidden()
                assert p.locator('#report-print-snapshot').evaluate("e=>getComputedStyle(e).direction==='rtl' && getComputedStyle(e).fontFamily.includes('Vazirmatn')")
                assert p.locator('#report-print-snapshot .report-metric small').first.evaluate("e=>parseFloat(getComputedStyle(e).fontSize)>=12")
                raw=p.pdf(prefer_css_page_size=True,print_background=True,display_header_footer=False)
                assert raw.startswith(b'%PDF-') and len(raw)>1000 and b'%%EOF' in raw[-128:]
                # Fixed short report fixture must fit without reducing type size.
                assert len(re.findall(rb'/Type\s*/Page\b',raw))==1, 'short report spills onto another sheet'
                if evidence is not None:
                    (evidence/(db+'-report-print-'+('financial' if financial else 'reader')+'-'+kind+'.pdf')).write_bytes(raw)
                check(db+' REP-03 real Chromium A4 PDF '+('financial' if financial else 'restricted reader')+' '+kind,True)
            finally:p.emulate_media(media='screen')
        def record(req):
            if req.method=='POST' and (urllib.parse.urlsplit(req.url).path.endswith('/api/report/summary') or urllib.parse.parse_qs(urllib.parse.urlsplit(req.url).query).get('route')==['report/summary']):reads.append(req.post_data_json['event'])
        p.on('request',record)
        try:
            with p.expect_download() as downloaded:p.locator('#report-csv').click()
            csv_text=Path(downloaded.value.path()).read_text(encoding='utf-8-sig')
            assert 'ظرفیت کل' in csv_text and 'رویداد آزمایشی ساده' in csv_text and ('دریافتی خالص' in csv_text)==financial and ('مبالغ برگشتی' in csv_text)==financial and 'نمونه آزمایشی' not in csv_text
            p.evaluate("""()=>{window.__euxOriginalPrint=window.print;window.__euxPrint=null;window.print=()=>{const s=document.querySelector('#report-print-snapshot');window.__euxPrint={text:s?.textContent||'',interactive:s?.querySelectorAll('button,input,select,textarea,form').length,finance:!!s?.querySelector('.report-net')};};}""")
            try:
                p.locator('#report-print').click();p.wait_for_function('window.__euxPrint!==null')
                out=p.evaluate('window.__euxPrint');assert 'ظرفیت کل' in out['text'] and 'رویداد آزمایشی ساده' in out['text'] and out['finance']==financial and out['interactive']==0 and 'نمونه آزمایشی' not in out['text']
                actual_print_pdf('full')
            finally:p.evaluate("()=>{window.print=window.__euxOriginalPrint;delete window.__euxOriginalPrint;delete window.__euxPrint;window.dispatchEvent(new Event('afterprint'));}")
            expect(p.locator('#report-print-snapshot')).to_have_count(0)
            check(db+' freshly authorized CSV and print snapshot '+('financial' if financial else 'restricted reader'),reads==[eid,eid])
            # Configurable outputs use a fresh authorized report; no hidden financial
            # or person-level data is introduced by an export choice.
            p.locator('#report-export-options > summary').click()
            expect(p.locator('#export-finance-field')).to_be_visible() if financial else expect(p.locator('#export-finance-field')).to_be_hidden()
            p.locator('#export-capacity').uncheck();p.locator('#export-bookings').uncheck()
            if financial:p.locator('#export-finance').uncheck()
            p.locator('#export-title').fill('گزارش منتخب حضور');p.locator('#export-comment').fill('=1+1')
            with p.expect_download() as downloaded:p.locator('#report-csv').click()
            selected=Path(downloaded.value.path()).read_text(encoding='utf-8-sig')
            assert 'گزارش منتخب حضور' in selected and "'=1+1" in selected and 'حاضر' in selected and 'ظرفیت کل' not in selected and 'دریافتی خالص' not in selected
            p.evaluate("""()=>{window.__euxOriginalPrint=window.print;window.__euxPrint=null;window.print=()=>{const s=document.querySelector('#report-print-snapshot');window.__euxPrint={text:s?.textContent||'',interactive:s?.querySelectorAll('button,input,select,textarea,form').length,finance:!!s?.querySelector('.report-net')};};}""")
            try:
                p.locator('#report-print').click();p.wait_for_function('window.__euxPrint!==null')
                out=p.evaluate('window.__euxPrint');assert 'گزارش منتخب حضور' in out['text'] and 'حضور و پذیرش' in out['text'] and 'ظرفیت کل' not in out['text'] and out['finance'] is False and out['interactive']==0
                actual_print_pdf('selected')
            finally:p.evaluate("()=>{window.print=window.__euxOriginalPrint;delete window.__euxOriginalPrint;delete window.__euxPrint;window.dispatchEvent(new Event('afterprint'));}")
            assert reads==[eid,eid,eid,eid]
            p.locator('#export-capacity').check();p.locator('#export-bookings').check()
            if financial:p.locator('#export-finance').check()
            p.locator('#export-title').fill('');p.locator('#export-comment').fill('');p.locator('#report-export-options > summary').click()
            # Keep the original trace assertions for the independent lifecycle checks.
            reads[:]=[eid,eid]
            check(db+' REP-02/03 selected print and CSV content preserves fresh scope, explicit exclusions and CSV formula safety',True)
            # REP-02: actual authenticated summary responses, with artificial page lifecycle timing only.
            p.evaluate("""()=>{const q=window.__euxExportDelta={fetch:window.fetch,click:HTMLAnchorElement.prototype.click,print:window.print,ready:Object.getOwnPropertyDescriptor(document.fonts,'ready'),downloads:0,prints:0,gate:null,seen:false};
                HTMLAnchorElement.prototype.click=function(){if(this.download==='event-summary.csv'){q.downloads++;return;}return q.click.call(this);};window.print=()=>q.prints++;
                window.fetch=async(...args)=>{const res=await q.fetch(...args);const u=new URL(String(args[0]),location.href);if(q.gate&&(u.pathname.endsWith('/api/report/summary')||u.searchParams.get('route')==='report/summary')){q.seen=true;await q.gate;}return res;};}""")
            try:
                for control,kind in [('report-csv','visibility'),('report-print','pagehide')]:
                    p.evaluate("()=>{const q=window.__euxExportDelta;q.seen=false;q.gate=new Promise(resolve=>q.release=resolve);}")
                    p.locator('#'+control).click();p.wait_for_function('window.__euxExportDelta.seen')
                    p.evaluate("""kind=>{if(kind==='visibility'){Object.defineProperty(document,'hidden',{value:true,configurable:true});document.dispatchEvent(new Event('visibilitychange'));delete document.hidden;document.dispatchEvent(new Event('visibilitychange'));}else window.dispatchEvent(new Event('pagehide'));
                        const q=window.__euxExportDelta;q.release();q.gate=null;}""",kind)
                    expect(p.locator('#report')).to_have_attribute('aria-busy','false');expect(p.locator('#report')).to_be_visible()
                    assert p.evaluate("()=>{const q=window.__euxExportDelta;return q.downloads===0&&q.prints===0&&!document.querySelector('#report-print-snapshot');}")
                # Freeze font readiness after the installed print snapshot is constructed.
                p.evaluate("()=>{const q=window.__euxExportDelta;Object.defineProperty(document.fonts,'ready',{value:new Promise(resolve=>q.fontRelease=resolve),configurable:true});}")
                p.locator('#report-print').click();expect(p.locator('#report-print-snapshot')).to_have_count(1)
                p.evaluate("""()=>{const q=window.__euxExportDelta;window.dispatchEvent(new Event('pagehide'));q.fontRelease();if(q.ready)Object.defineProperty(document.fonts,'ready',q.ready);else delete document.fonts.ready;}""")
                expect(p.locator('#report')).to_have_attribute('aria-busy','false');expect(p.locator('#report-print-snapshot')).to_have_count(0)
                assert p.evaluate("()=>{const q=window.__euxExportDelta;return q.downloads===0&&q.prints===0&&!document.body.classList.contains('report-print-active');}")
                assert reads==[eid]*5
                check(db+' REP-02 actual summary lifecycle and font-wait cancellation suppress stale CSV and print for '+('financial' if financial else 'restricted reader'),True)
            finally:
                p.evaluate("""()=>{const q=window.__euxExportDelta;if(!q)return;q.release?.();q.fontRelease?.();window.fetch=q.fetch;HTMLAnchorElement.prototype.click=q.click;window.print=q.print;if(q.ready)Object.defineProperty(document.fonts,'ready',q.ready);else delete document.fonts.ready;delete window.__euxExportDelta;window.dispatchEvent(new Event('afterprint'));}""")
            with p.expect_download() as downloaded:p.locator('#report-csv').click()
            csv_text=Path(downloaded.value.path()).read_text(encoding='utf-8-sig')
            assert 'ظرفیت کل' in csv_text and 'رویداد آزمایشی ساده' in csv_text and ('دریافتی خالص' in csv_text)==financial and reads==[eid]*6
            check(db+' REP-02 fresh authorized CSV works after cancelled export '+('financial' if financial else 'restricted reader'),True)
            # REP-01/02/03: corrupt only the HTTP aggregate after a real authorized read.
            # The real database is unchanged; neither invalid screen nor output is accepted.
            def summary_url(value):
                u=urllib.parse.urlsplit(value);return u.path.endswith('/api/report/summary') or urllib.parse.parse_qs(u.query).get('route')==['report/summary']
            aggregate_relay=p.context.new_page();aggregate_relay.goto(asset('events-public.html'))
            p.evaluate("""()=>{const q=window.__euxAggregateTest={click:HTMLAnchorElement.prototype.click,print:window.print,downloads:0,prints:0};HTMLAnchorElement.prototype.click=function(){if(this.download==='event-summary.csv'){q.downloads++;return;}return q.click.call(this);};window.print=()=>q.prints++;}""")
            try:
                for control,kind in [('report-csv','categories'),('report-print','ledger' if financial else 'attendance')]:
                    actual=[]
                    def inconsistent_summary(route):
                        d=relay_read(aggregate_relay,route.request)
                        assert d['event']==eid and (d['finance'] is not None)==financial
                        assert d['paid_people']+d['free_people']+d['invited_people']==d['confirmed_people']
                        assert d['remaining_people']==d['confirmed_people']-d['admitted_people']
                        if financial:assert int(d['finance']['net_irr'])==int(d['finance']['receipts_irr'])-int(d['finance']['refunds_irr'])
                        actual.append(d)
                        if kind=='categories':bad=dict(d,paid_people=d['paid_people']+1)
                        elif kind=='attendance':bad=dict(d,remaining_people=d['remaining_people']+1)
                        else:bad=dict(d,finance=dict(d['finance'],net_irr=str(int(d['finance']['net_irr'])+1)))
                        route.fulfill(status=200,content_type='application/json',body=json.dumps(bad))
                    p.route(summary_url,inconsistent_summary)
                    try:
                        p.locator('#'+control).click()
                        expect(p.locator('#report')).to_be_hidden()
                        expect(p.locator('#note')).to_contain_text('آمار گزارش ناسازگار است')
                        expect(p.locator('#refresh')).to_be_visible();expect(p.locator('#refresh')).to_be_enabled()
                        expect(p.locator('#report-print-snapshot')).to_have_count(0)
                        assert len(actual)==1 and p.evaluate("()=>{const q=window.__euxAggregateTest;return q.downloads===0&&q.prints===0;}")
                        if evidence is not None and kind=='categories':
                            view=p.viewport_size
                            for width in (390,1440):
                                p.set_viewport_size({'width':width,'height':900})
                                p.locator('#note').scroll_into_view_if_needed()
                                assert p.evaluate('document.documentElement.scrollWidth<=innerWidth+1')
                                p.screenshot(path=str(evidence/(db+'-report-invalid-'+('financial' if financial else 'reader')+'-'+str(width)+'.png')),animations='disabled')
                            p.set_viewport_size(view)
                    finally:p.unroute(summary_url,inconsistent_summary)
                    p.locator('#refresh').click();expect(p.locator('#report')).to_be_visible();expect(p.locator('#event')).to_have_value(eid)
                    expect(p.locator('#finance')).to_be_visible() if financial else expect(p.locator('#finance')).to_be_hidden()
                    expect(p.locator('#note')).not_to_contain_text('آمار گزارش ناسازگار است')
                check(db+' REP-01/02/03 inconsistent real summary response rejected before render or export; authorized recovery '+('financial' if financial else 'restricted reader'),True)
            finally:
                p.evaluate("()=>{const q=window.__euxAggregateTest;HTMLAnchorElement.prototype.click=q.click;window.print=q.print;delete window.__euxAggregateTest;window.dispatchEvent(new Event('afterprint'));}");aggregate_relay.close()
        finally:p.remove_listener('request',record)
    page.goto(url);expect(page.locator('#public-status')).to_have_text('فعلاً رویدادی منتشر نشده است.');expect(page.locator('#manage-entry')).to_be_visible();check(db+' root public even with manager session',page.locator('#login').count()==0);page.locator('#manage-entry').click();expect(page.locator('#new')).to_be_visible()
    page.locator('#new').click();expect(page.locator('#editor')).to_be_visible();expect(page.locator('#overview')).to_be_hidden();page.locator('#title').fill('رویداد آزمایشی ساده');page.locator('#venue').fill('سالن نمونه');page.locator('#capacity').fill('30');page.locator('.quantity-control').filter(has=page.locator('#capacity')).get_by_role('button',name=re.compile('افزایش')).click();expect(page.locator('#capacity')).to_have_value('31');page.locator('.quantity-control').filter(has=page.locator('#capacity')).get_by_role('button',name=re.compile('کاهش')).click();expect(page.locator('#capacity')).to_have_value('30')
    # Browse a future month without accidentally committing a date, then choose a day.
    start=page.locator('#start-date');expect(page.locator('#refresh')).to_be_hidden();expect(start.locator('summary')).to_be_visible();expect(page.locator('#start-date-day')).to_be_hidden();expect(page.locator('#start-date-year')).to_be_hidden();before=page.locator('#start-date-month').input_value();start.locator('summary').click();expect(start.get_by_label('سال تقویم')).to_be_visible();shot('event-calendar');start.get_by_role('button',name='ماه بعد').click();expect(page.locator('#start-date-month')).to_have_value(before);start.locator('.jalali-grid button').first.click();expect(page.locator('#end-date-month')).to_have_value(page.locator('#start-date-month').input_value());page.locator('#start-time-hour').select_option('17');page.locator('#start-time-minute').select_option('30');page.locator('#end-time-hour').select_option('19');page.locator('#end-time-minute').select_option('45');expect(page.locator('#start-time')).to_have_value('17:30');expect(page.locator('#end-time')).to_have_value('19:45');check(db+' bounded date time quantity controls',True);page.locator('#price').fill('650000');shot('event-editor')
    changes=[]
    def mutation(r):
        route=urllib.parse.parse_qs(urllib.parse.urlsplit(r.url).query).get('route',[''])[0]
        if r.method=='POST' and route in ('manage/save','manage/action'):changes.append(route)
    page.on('request',mutation)
    # EVT-01: an invalid chronological order must not open the publication confirmation
    # or submit any command. The actual generated time control must get visible focus.
    previous_view=page.viewport_size
    invalid_dialogs=[]
    def record_invalid_dialog(dialog):
        invalid_dialogs.append(dialog.message);dialog.dismiss()
    page.on('dialog',record_invalid_dialog)
    page.set_viewport_size({'width':390,'height':844})
    assert all(page.locator('#start-date-'+part).input_value()==page.locator('#end-date-'+part).input_value() for part in ('year','month','day'))
    page.locator('#end-time-hour').select_option('17');page.locator('#end-time-minute').select_option('00')
    page.locator('#save-publish').click()
    expect(page.locator('#event-editor-validation')).to_have_text('پایان باید بعد از شروع باشد.')
    expect(page.locator('#end-time-hour')).to_be_focused();expect(page.locator('#end-time-hour')).to_have_attribute('aria-invalid','true')
    assert 'event-editor-validation' in page.locator('#end-time-hour').get_attribute('aria-describedby').split()
    assert page.locator('#end-time-hour').evaluate("e=>{const r=e.getBoundingClientRect(),h=document.querySelector('.topbar').getBoundingClientRect();return r.top>=h.bottom-1&&r.bottom<=innerHeight+1}")
    assert not changes and not invalid_dialogs
    shot('event-invalid-end-time-mobile')
    page.set_viewport_size({'width':1440,'height':1000});page.locator('#save').click()
    expect(page.locator('#end-time-hour')).to_be_focused();expect(page.locator('#event-editor-validation')).to_have_count(1)
    assert not changes and not invalid_dialogs;shot('event-invalid-end-time-desktop')
    # Editing unrelated fields or an insufficient time correction must not conceal a current error.
    page.locator('#title').fill('ویرایش آزمایشی عنوان');expect(page.locator('#event-editor-validation')).to_have_text('پایان باید بعد از شروع باشد.')
    page.locator('#title').fill('رویداد آزمایشی ساده');page.locator('#end-time-minute').select_option('15')
    expect(page.locator('#event-editor-validation')).to_have_count(1);expect(page.locator('#end-time-hour')).to_have_attribute('aria-invalid','true')
    assert not changes and not invalid_dialogs
    shot('event-invalid-after-unrelated-edit')
    # A real calendar choice resolves the same chronology error without another submit.
    end_picker=page.locator('#end-date');end_picker.locator('summary').click();end_picker.locator('.jalali-grid button').nth(1).click()
    expect(page.locator('#event-editor-validation')).to_have_count(0);expect(page.locator('#end-time-hour')).not_to_have_attribute('aria-invalid','true')
    assert not changes and not invalid_dialogs
    page.locator('#end-time-hour').select_option('19');page.locator('#end-time-minute').select_option('45')
    end_picker.locator('summary').click();end_picker.locator('.jalali-grid button').first.click()
    assert all(page.locator('#start-date-'+part).input_value()==page.locator('#end-date-'+part).input_value() for part in ('year','month','day'))
    check(db+' EVT-01 outstanding validation remains until actual correction without mutation',not changes and not invalid_dialogs)
    expect(page.locator('#event-editor-validation')).to_have_count(0);expect(page.locator('#end-time-hour')).not_to_have_attribute('aria-invalid','true')
    expect(page.locator('#title')).to_have_value('رویداد آزمایشی ساده');expect(page.locator('#capacity')).to_have_value('30');expect(page.locator('#price')).to_have_value('650000')
    page.remove_listener('dialog',record_invalid_dialog);page.set_viewport_size(previous_view)
    check(db+' EVT-01 invalid chronology focuses actual time control before confirmation, no write, draft preserved',True)
    page.once('dialog',lambda dialog:dialog.accept());page.locator('#save-publish').click();expect(page.locator('#cards')).to_contain_text('رویداد آزمایشی ساده');check(db+' UI creates publishes opens in one request',changes==['manage/save']);shot('events')
    def api(name,body=None):
        r=page.evaluate('''async ({name,body})=>{const s=await fetch('api/session').then(r=>r.json());const r=await fetch('api/'+name,body===null?{}:{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrf},body:JSON.stringify(body)});return [r.status,await r.json()]}''',{'name':name,'body':body});assert r[0]==200,(name,r[0]);return r[1]
    if db=='sz_v3_browser_direct':
        # Installed event media: failed read, read-only recovery, actual upload and removal.
        import base64
        media_event=next(x for x in api('manage/list',{})['events'] if x['title']=='رویداد آزمایشی ساده');media_id=media_event['id'];media_before=api('media/list',{'event':media_id});assert not media_before['images']
        # A published event without media has no empty poster/album frame and still offers registration.
        empty_guest=ctx.browser.new_context(ignore_https_errors=True,viewport={'width':390,'height':900})
        try:
            ep=empty_guest.new_page()
            with ep.expect_response(lambda r:r.request.method=='GET' and urllib.parse.parse_qs(urllib.parse.urlsplit(r.url).query).get('route')==['public/media']):
                ep.goto(asset('events-public.html')+'#'+media_event['slug'])
            expect(ep.locator('#public-events article')).to_have_count(1)
            expect(ep.locator('.catalog-cta')).to_be_visible();expect(ep.locator('.public-media-frame')).to_have_count(0);expect(ep.locator('.public-media-grid')).to_have_count(0)
            if evidence is not None:ep.screenshot(path=str(evidence/(db+'-media-public-empty-390.png')),animations='disabled')
            check(db+' PUB-01 actual no-image event retains registration without empty media frames',True)
        finally:empty_guest.close()
        media_card=page.locator('#cards .event-card').filter(has_text='رویداد آزمایشی ساده');media_card.locator('details > summary').first.click()
        def media_list_url(value):return urllib.parse.parse_qs(urllib.parse.urlsplit(value).query).get('route')==['media/list']
        media_writes=[]
        def media_trace(req):
            route=urllib.parse.parse_qs(urllib.parse.urlsplit(req.url).query).get('route',[''])[0]
            if req.method=='POST' and route in ('media/upload','media/remove','media/layout'):media_writes.append(route)
        page.on('request',media_trace);page.route(media_list_url,lambda route:route.abort('failed'));media_card.get_by_role('button',name='تصاویر',exact=True).click();expect(page.locator('#media-panel')).to_be_visible();expect(page.locator('#media-read-retry')).to_be_enabled();expect(page.locator('#media-upload')).to_be_disabled();expect(page.locator('#media-file')).to_be_disabled();expect(page.locator('#media-images .media-item')).to_have_count(0);expect(page.locator('#media-read-retry')).to_be_focused();assert not media_writes;expect(page.locator('#note')).to_be_hidden();expect(page.locator('#media-read-status')).to_contain_text('دریافت فهرست تصاویر ممکن نشد');shot('event-media-read-outage')
        page.unroute(media_list_url);page.locator('#media-read-retry').click();expect(page.locator('#media-read-retry')).to_be_hidden();expect(page.locator('#media-upload')).to_be_enabled();expect(page.locator('#media-title')).to_be_focused();assert api('media/list',{'event':media_id})==media_before and not media_writes;expect(page.locator('#note')).to_be_hidden();expect(page.locator('#media-read-status')).not_to_contain_text('دریافت فهرست تصاویر ممکن نشد');check(db+' EVT-03 media list retry is read-only and writes stay locked until authoritative list',True)
        image=page.evaluate("""()=>{const c=document.createElement('canvas');c.width=480;c.height=480;const x=c.getContext('2d'),g=x.createLinearGradient(0,0,480,480);g.addColorStop(0,'#e8dbc4');g.addColorStop(1,'#267b75');x.fillStyle=g;x.fillRect(0,0,480,480);x.fillStyle='#16443f';x.fillRect(40,40,400,128);x.fillStyle='#fff4d8';x.textAlign='center';x.direction='rtl';x.font='36px sans-serif';x.fillText('مجال سکنا',240,112);x.font='22px sans-serif';x.fillText('رویدادهای پیش رو',240,148);for(let i=0;i<5;i++){x.fillStyle=i%2?'#e7bb78':'#244c48';x.beginPath();x.arc(95+i*72,285,32,0,Math.PI*2);x.fill();}x.fillStyle='#fff4d8';x.fillText('۲۵ دی | ساعت ۱۷',240,407);return c.toDataURL('image/png').split(',')[1]}""");page.locator('#media-file').set_input_files({'name':'synthetic-cover.png','mimeType':'image/png','buffer':base64.b64decode(image)});page.once('dialog',lambda dialog:dialog.accept());page.locator('#media-upload').click();expect(page.locator('#media-images .media-item')).to_have_count(1);expect(page.locator('#media-upload')).to_be_enabled();stored=api('media/list',{'event':media_id});assert stored['version']==media_before['version']+1 and len(stored['images'])==1 and stored['images'][0]['role']=='cover' and media_writes==['media/upload'];shot('event-media-cover')
        # A cover replacement is explicit and cancellation performs no mutation.
        expect(page.locator('#media-upload')).to_have_text('جایگزینی تصویر شاخص')
        page.locator('#media-file').set_input_files({'name':'replacement.png','mimeType':'image/png','buffer':base64.b64decode(image)})
        page.once('dialog',lambda dialog:dialog.dismiss());page.locator('#media-upload').click()
        assert api('media/list',{'event':media_id})==stored and media_writes==['media/upload']
        page.once('dialog',lambda dialog:dialog.accept());page.locator('#media-upload').click()
        expect(page.locator('#media-file')).to_have_value('');replacement=api('media/list',{'event':media_id})
        assert replacement['version']==stored['version']+1 and len(replacement['images'])==1 and replacement['images'][0]['id']!=stored['images'][0]['id']
        check(db+' EVT-03 confirmed cover replacement is atomic and declined replacement is not sent',True)
        stored=replacement
        page.once('dialog',lambda dialog:dialog.accept());page.locator('#media-images').get_by_role('button',name='حذف تصویر',exact=True).click();expect(page.locator('#media-images .media-item')).to_have_count(0);expect(page.locator('#media-upload')).to_be_enabled();removed=api('media/list',{'event':media_id});assert removed['version']==stored['version']+1 and not removed['images'] and media_writes==['media/upload','media/upload','media/remove'];check(db+' EVT-03 actual cover upload and removal preserve exact event versions',True)
        page.locator('#media-role').select_option('gallery')
        for idx in range(8):
            page.locator('#media-file').set_input_files({'name':f'gallery-{idx}.png','mimeType':'image/png','buffer':base64.b64decode(image)})
            page.once('dialog',lambda dialog:dialog.accept());page.locator('#media-upload').click()
            expect(page.locator('#media-images .media-item')).to_have_count(idx+1)
            if idx<7:expect(page.locator('#media-upload')).to_be_enabled()
        expect(page.locator('#media-operation-hint')).to_contain_text('آلبوم تکمیل است')
        expect(page.locator('#media-file')).to_be_disabled();expect(page.locator('#media-upload')).to_be_disabled()
        full=api('media/list',{'event':media_id});assert full['version']==removed['version']+8 and len(full['images'])==8 and all(x['role']=='gallery' for x in full['images'])
        assert media_writes==['media/upload','media/upload','media/remove']+['media/upload']*8
        shot('event-gallery-full')
        page.once('dialog',lambda dialog:dialog.accept());page.locator('#media-images .media-item').first.get_by_role('button',name='حذف تصویر',exact=True).click()
        expect(page.locator('#media-images .media-item')).to_have_count(7);expect(page.locator('#media-upload')).to_be_enabled();expect(page.locator('#media-file')).to_be_enabled()
        assert api('media/list',{'event':media_id})['version']==full['version']+1
        check(db+' EVT-03 eight real gallery items stop upload until removal without extra mutation',True)
        # EVT-03: return to the same event action even after the existing mutations rebuilt the cards.
        writes_before_close=list(media_writes)
        page.locator('#media-close').click();expect(page.locator('#cards')).to_be_visible()
        media_opener=media_card.get_by_role('button',name='تصاویر',exact=True)
        expect(media_opener).to_be_focused();expect(media_opener).to_have_attribute('data-media-event',media_id)
        assert media_opener.evaluate("e=>!e.closest('details') && e.getBoundingClientRect().width>0")
        shot('event-media-opener-restored')
        # Healthy open is a read of the same installed event, not another mutation.
        media_opener.press('Enter');expect(page.locator('#media-title')).to_be_focused()
        expect(page.locator('#media-images .media-item')).to_have_count(7)
        shot('event-media-heading-focus')
        page.locator('#media-close').click();expect(media_opener).to_be_focused()
        assert media_writes==writes_before_close
        check(db+' EVT-03 exact media opener and heading focus across error retry and rebuilt event list without additional mutation',True)
        # Media delta: use the same seven existing assets, not a second upload.
        media_opener.press('Enter');expect(page.locator('#media-title')).to_be_focused()
        prior=api('media/list',{'event':media_id});order=[m['id'] for m in prior['images']];assert len(order)==7
        def item(mid):return page.locator('#media-images [data-asset="'+mid+'"]')
        def choose_cover(mid):
            page.once('dialog',lambda dialog:dialog.accept());item(mid).get_by_role('button',name=re.compile('^انتخاب به‌عنوان شاخص')).click()
            expect(page.locator('#media-images .media-cover')).to_have_attribute('data-asset',mid);expect(page.locator('#media-upload')).to_be_enabled()
        choose_cover(order[0]);first=api('media/list',{'event':media_id})
        assert first['version']==prior['version']+1 and first['images'][0]['role']=='cover' and first['images'][0]['id']==order[0]
        assert [x['id'] for x in first['images'] if x['role']=='gallery']==order[1:]
        choose_cover(order[2]);second=api('media/list',{'event':media_id});expected=[order[1],order[0],*order[3:]]
        assert second['version']==first['version']+1 and second['images'][0]['id']==order[2] and [x['id'] for x in second['images'] if x['role']=='gallery']==expected
        page.once('dialog',lambda dialog:dialog.accept());item(order[0]).get_by_role('button',name=re.compile('^قبلی')).click()
        expect(page.locator('#media-images .media-item').nth(1)).to_have_attribute('data-asset',order[0]);expect(page.locator('#media-upload')).to_be_enabled()
        arranged=api('media/list',{'event':media_id});assert arranged['version']==second['version']+1
        assert [x['id'] for x in arranged['images'] if x['role']=='gallery']==[order[0],order[1],*order[3:]]
        assert set(x['id'] for x in arranged['images'])==set(order) and media_writes[len(writes_before_close):]==['media/layout']*3
        check(db+' EVT-03 cover promotion swap and gallery reorder preserve all original assets and receipt versions',True)
        # Exact invalid complete-set layouts cannot change version or associations.
        for invalid_cover,invalid_gallery,v,expected_status in [(order[2],[order[0]]*6,arranged['version'],400),(order[2],[str(uuid.uuid4()),*order[1:2],*order[3:]],arranged['version'],400),(order[2],[order[0],order[1],*order[3:]],arranged['version']-1,409)]:
            payload={'event':media_id,'version':v,'cover':invalid_cover,'gallery':invalid_gallery,'receipt_key':uuid.uuid4().hex}
            marker={'key':payload['receipt_key'],'scope':'manage-media','id':media_id,'version':v,'digest':hashlib.sha256(('/api/media/layout\n'+json.dumps(payload,separators=(',',':'))).encode()).hexdigest()}
            assert api('manage/begin',marker)['pending']==marker
            rejected=page.evaluate("""async body=>{const s=await fetch('api/session').then(r=>r.json());const r=await fetch('api/media/layout',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrf},body:JSON.stringify(body)});return [r.status,await r.json()]}""",payload)
            assert rejected[0]==expected_status and api('media/list',{'event':media_id})==arranged
            assert api('manage/fence',marker)['fenced'] is True;api('manage/ack',marker)
        assert api('manage/pending',{})['pending'] is None
        check(db+' EVT-03 invalid duplicate foreign and stale media layouts cannot mutate links or version',True)
        # Re-read after the direct protocol controls before UI writes.
        page.locator('#media-close').click();expect(media_opener).to_be_focused();media_opener.press('Enter');expect(page.locator('#media-title')).to_be_focused()
        page.locator('#media-role').select_option('gallery')
        def graphic(w,h,label,mime,rotate=False):
            return base64.b64decode(page.evaluate("""({w,h,label,mime,rotate})=>{const c=document.createElement('canvas');c.width=w;c.height=h;const x=c.getContext('2d');const g=x.createLinearGradient(0,0,w,h);g.addColorStop(0,'#e6d9c4');g.addColorStop(.55,'#789b8d');g.addColorStop(1,'#183b43');x.fillStyle=g;x.fillRect(0,0,w,h);x.strokeStyle='#fff4dc';x.lineWidth=Math.max(2,w/140);x.strokeRect(w*.08,h*.08,w*.84,h*.84);x.fillStyle='#153739';x.fillRect(w*.1,h*.14,w*.8,h*.28);x.fillStyle='#fff4dc';x.font=Math.round(w*.065)+'px sans-serif';x.textAlign='center';x.direction='rtl';x.fillText(label,w/2,h*.26,w*.73);x.font=Math.round(w*.038)+'px sans-serif';x.fillText('سکنا | تجربه‌های تازه',w/2,h*.35,w*.73);for(let i=0;i<7;i++){x.fillStyle=i%2?'#e7bb78':'#244c48';x.beginPath();x.arc(w*(.18+i*.105),h*.67+(i%2)*h*.07,w*.038,0,Math.PI*2);x.fill();}x.fillStyle='#fff4dc';x.fillText('۲۵ دی | ساعت ۱۷',w/2,h*.86,w*.75);if(rotate){const raw=document.createElement('canvas');raw.width=h;raw.height=w;const y=raw.getContext('2d');y.translate(0,w);y.rotate(-Math.PI/2);y.drawImage(c,0,0);return raw.toDataURL(mime,.92).split(',')[1];}return c.toDataURL(mime,.92).split(',')[1]}""",{'w':w,'h':h,'label':label,'mime':mime,'rotate':rotate}))
        portrait=graphic(720,1000,'ورکشاپ عطرسازی','image/png')
        landscape=graphic(600,1000,'شب موسیقی سکنا','image/jpeg',rotate=True)
        import struct
        # A standard bounded APP1 orientation=6 fixture, no real customer metadata.
        tiff=b'II'+struct.pack('<HIH',42,8,1)+struct.pack('<HHIHH',0x0112,3,1,6,0)+struct.pack('<I',0)
        exif=b'Exif\x00\x00'+tiff
        rotated=landscape[:2]+b'\xff\xe1'+struct.pack('>H',len(exif)+2)+exif+landscape[2:]
        # Open a third slot for a true landscape poster, preserving the previous layout proof.
        removed_asset=order[-1];page.once('dialog',lambda dialog:dialog.accept());item(removed_asset).get_by_role('button',name='حذف تصویر',exact=True).click()
        expect(item(removed_asset)).to_have_count(0);expect(page.locator('#media-upload')).to_be_enabled();arranged=api('media/list',{'event':media_id});order.remove(removed_asset)
        # Oversized dimensions are reduced in the browser; never transmit the oversized original.
        horizontal=graphic(5000,3000,'نشست هنری سکنا','image/jpeg')
        assert len(horizontal)>0
        malformed=b'not an image';page.locator('#media-file').set_input_files({'name':'invalid.png','mimeType':'image/png','buffer':malformed})
        expect(page.locator('#media-upload-status')).to_contain_text('آماده نشد');assert api('media/list',{'event':media_id})==arranged
        before_batch=len(media_writes)
        page.locator('#media-file').set_input_files([{'name':'poster-fa.png','mimeType':'image/png','buffer':portrait},{'name':'horizontal.jpg','mimeType':'image/jpeg','buffer':horizontal},{'name':'phone-rotated.jpg','mimeType':'image/jpeg','buffer':rotated}])
        expect(page.locator('#media-preview img')).to_have_count(3);expect(page.locator('#media-selection-status')).to_contain_text('هنوز ذخیره نشده است')
        expect(page.locator('#media-preview')).to_contain_text('آماده ارسال');assert page.locator('#media-form').evaluate("el=>Boolean(el.compareDocumentPosition(document.getElementById('media-images')) & Node.DOCUMENT_POSITION_FOLLOWING)")
        assert len(media_writes)==before_batch and api('media/list',{'event':media_id})==arranged
        shot('event-media-multiple-preview')
        # Stop one actual upload before dispatch; only an authoritative fence permits retry.
        def upload_url(value):return urllib.parse.parse_qs(urllib.parse.urlsplit(value).query).get('route')==['media/upload']
        page.route(upload_url,lambda route:route.abort('failed'))
        page.once('dialog',lambda dialog:dialog.accept());page.locator('#media-upload').click()
        expect(page.locator('#event-pending')).to_be_visible();expect(page.locator('#media-preview [data-media-state=unknown]')).to_have_count(1)
        assert api('media/list',{'event':media_id})==arranged
        page.unroute(upload_url);page.locator('#event-pending-details > summary').click();expect(page.locator('#event-pending-fence')).to_be_visible();page.once('dialog',lambda dialog:dialog.accept());page.locator('#event-pending-fence').click()
        expect(page.locator('#event-pending')).to_be_hidden();expect(page.locator('#media-panel')).to_be_visible();expect(page.locator('#media-preview img')).to_have_count(3);expect(page.locator('#media-preview [data-media-state=retry]')).to_have_count(1)
        check(db+' FIELD-MEDIA pre-dispatch failure fenced, selection preserved, no event mutation',True)
        # Commit the second actual upload, but lose only its response. No duplicate is allowed.
        sent=[]
        def lose_second(route):
            sent.append(1)
            if len(sent)==2:
                # Browser host-resolver-rules do not apply to the APIRequestContext.
                # Preserve the actual authenticated request, including Host, body and CSRF.
                req=route.request;u=urllib.parse.urlsplit(req.url)
                target=urllib.parse.urlsplit(url)
                assert req.method=='POST' and u.scheme=='https' and u.hostname.endswith('.qa.invalid') and u.netloc==target.netloc and u.port
                headers=req.all_headers();headers['host']=u.netloc
                dst=urllib.parse.urlunsplit(('https','127.0.0.1:'+str(u.port),u.path,u.query,''))
                response=route.fetch(url=dst,headers=headers,max_redirects=0,timeout=20000)
                assert response.ok
                route.abort('failed')
            else:route.continue_()
        page.route(upload_url,lose_second);page.once('dialog',lambda dialog:dialog.accept());page.locator('#media-upload').click()
        expect(page.locator('#event-pending')).to_be_visible();expect(page.locator('#media-preview [data-media-state=unknown]')).to_have_count(1)
        committed=api('media/list',{'event':media_id});assert committed['version']==arranged['version']+2 and len(committed['images'])==8
        page.unroute(upload_url);before_receipt=len(media_writes);expect(page.locator('#event-pending-reference')).not_to_have_attribute('open','');expect(page.locator('#media-preview [data-media-receipt]')).to_be_enabled();shot('field-media-unknown')
        page.locator('#media-preview [data-media-receipt]').click();expect(page.locator('#event-pending')).to_be_hidden();expect(page.locator('#media-panel')).to_be_visible();expect(page.locator('#media-preview [data-media-state=committed]')).to_have_count(2);expect(page.locator('#media-preview img')).to_have_count(1)
        assert len(media_writes)==before_receipt and api('media/list',{'event':media_id})==committed
        expect(page.locator('#media-upload')).to_contain_text('ارسال فقط');shot('field-media-recovered-queue');page.once('dialog',lambda dialog:dialog.accept());page.locator('#media-upload').click()
        expect(page.locator('#media-images .media-item')).to_have_count(9);expect(page.locator('#media-preview')).to_be_hidden();expect(page.locator('#media-operation-hint')).to_contain_text('آلبوم تکمیل است')
        expect(page.locator('#media-upload-status')).to_be_hidden()
        batch=api('media/list',{'event':media_id});assert batch['version']==arranged['version']+3 and media_writes[before_batch:]==['media/upload']*4
        public=api('public/media')['images'];new_ids=[x['id'] for x in batch['images'] if x['id'] not in order]
        dims={x['id']:(x['width'],x['height']) for x in public if x['id'] in new_ids}
        assert dims[new_ids[0]]==(720,1000) and dims[new_ids[1]]==(1600,960) and dims[new_ids[2]]==(600,1000)
        check(db+' EVT-03 oversized 15MP image prepared before upload; malformed selection rejected without write; form before album',True)
        check(db+' EVT-03 three varied previewed files uploaded once each with exact receipt versions and phone orientation',True)
        page.locator('#media-close').click();expect(media_opener).to_be_focused()
        guest_media_ctx=ctx.browser.new_context(ignore_https_errors=True,viewport={'width':390,'height':900});guest_media=guest_media_ctx.new_page()
        try:
            # Delay one genuine thumbnail request, never synthesize image bytes.
            held_thumb=[];thumb_id=new_ids[1]
            def target_thumb(value):
                q=urllib.parse.parse_qs(urllib.parse.urlsplit(value).query)
                return q.get('route')==['media/image'] and q.get('id')==[thumb_id] and q.get('variant')==['thumb']
            def hold_thumb(route):held_thumb.append(route)
            guest_media.route(target_thumb,hold_thumb)
            guest_media.goto(asset('events-public.html')+'#'+media_event['slug'],wait_until='domcontentloaded')
            expect(guest_media.locator('.public-media-grid button')).to_have_count(8)
            expect(guest_media.locator('.public-media-cover img')).to_be_visible()
            poster_button=guest_media.locator('.public-media-grid button').nth(6);slow_img=poster_button.locator('img')
            poster_button.scroll_into_view_if_needed()
            import time
            until=time.monotonic()+15
            while not held_thumb and time.monotonic()<until:guest_media.wait_for_timeout(50)
            assert len(held_thumb)==1 and not slow_img.evaluate('img=>img.complete')
            stable_before=poster_button.bounding_box();cta=guest_media.locator('.catalog-cta');expect(cta).to_be_enabled()
            if evidence is not None:guest_media.screenshot(path=str(evidence/(db+'-media-public-slow-390.png')),animations='disabled')
            held_thumb[0].continue_();guest_media.unroute(target_thumb,hold_thumb)
            expect(slow_img).to_have_js_property('complete',True);assert slow_img.evaluate('img=>img.naturalWidth>0')
            stable_after=poster_button.bounding_box();assert all(abs(stable_before[k]-stable_after[k])<=2 for k in ('x','y','width','height'))
            # Compare actual full and thumb JPEG bodies and dimensions for the prepared large poster.
            sizes=guest_media.evaluate("""async id=>{const out=[];for(const variant of ['full','thumb']){const raw='api/media/image?id='+encodeURIComponent(id)+'&variant='+variant;const r=await fetch(window.SoknaRoute?.url(raw)||raw);if(!r.ok||r.headers.get('Content-Type')!=='image/jpeg')throw Error('image response');const b=await r.blob(),im=await createImageBitmap(b);out.push({bytes:b.size,w:im.width,h:im.height});im.close();}return out;}""",thumb_id)
            assert sizes[0]['w']==1600 and sizes[0]['h']==960 and sizes[0]['bytes']<=1048576 and sizes[1]['w']==640 and sizes[1]['h']==384 and 0<sizes[1]['bytes']<sizes[0]['bytes']
            check(db+' PUB-01 real delayed thumbnail keeps frame stable and full image larger and bounded; booking action independent',True)
            for width in (390,1440):
                guest_media.set_viewport_size({'width':width,'height':900})
                poster_button.scroll_into_view_if_needed();expect(poster_button).to_be_enabled()
                # Wait for the actual lazy thumbnail pixels, not just a rendered empty frame.
                for thumb in guest_media.locator('.public-media-grid img').all():
                    thumb.scroll_into_view_if_needed();expect(thumb).to_have_js_property('complete',True);assert thumb.evaluate('img=>img.naturalWidth>0')
                poster_button.scroll_into_view_if_needed();assert guest_media.evaluate('document.documentElement.scrollWidth<=innerWidth+1')
                assert guest_media.locator('.public-media-grid img').nth(6).evaluate('img=>img.naturalWidth<=640 && img.naturalHeight<=640')
                if evidence is not None:guest_media.screenshot(path=str(evidence/(db+'-media-public-album-'+str(width)+'.png')),animations='disabled')
                poster_button.click();expect(guest_media.locator('#media-viewer')).to_be_visible();expect(guest_media.locator('#media-viewer-close')).to_be_focused()
                expect(guest_media.locator('#media-viewer-image')).to_have_attribute('alt',re.compile('تصویر'))
                expect(guest_media.locator('#media-viewer-next')).to_be_enabled();guest_media.locator('#media-viewer-next').click();expect(guest_media.locator('#media-viewer-next')).to_be_disabled();expect(guest_media.locator('#media-viewer-image')).to_have_js_property('complete',True);assert guest_media.locator('#media-viewer-image').evaluate('img=>img.naturalWidth===600 && img.naturalHeight===1000')
                if evidence is not None:guest_media.screenshot(path=str(evidence/(db+'-media-public-viewer-'+str(width)+'.png')),animations='disabled')
                guest_media.keyboard.press('Escape');expect(guest_media.locator('#media-viewer')).to_be_hidden();expect(poster_button).to_be_focused()
            check(db+' PUB-01 actual public album and viewer preserve responsive fit navigation and Escape focus',True)
        finally:guest_media_ctx.close()
        page.remove_listener('request',media_trace)
    # A committed lifecycle mutation followed by a failed read must never look like an uncommitted write.
    e=next(x for x in api('manage/list',{})['events'] if x['title']=='رویداد آزمایشی ساده');eid=e['id']
    card=page.locator('#cards .event-card').filter(has_text='رویداد آزمایشی ساده')
    if not card.locator('details').first.evaluate('e=>e.open'):card.locator('details > summary').first.click()
    card.get_by_text('تنظیم جداگانه انتشار و ثبت‌نام',exact=True).click()
    def event_list_url(value):return urllib.parse.parse_qs(urllib.parse.urlsplit(value).query).get('route')==['manage/list']
    prior=len(changes);page.route(event_list_url,lambda route:route.abort('failed'));page.once('dialog',lambda dialog:dialog.accept());card.get_by_role('button',name='بستن ثبت‌نام',exact=True).click()
    expect(page.locator('#event-write-receipt')).to_be_visible();expect(page.locator('#event-write-message')).to_contain_text('تغییر وضعیت رویداد ثبت شد');expect(page.locator('#event-write-retry')).to_be_focused();expect(card.get_by_role('button',name='ویرایش',exact=True)).to_be_disabled();assert len(changes)==prior+1;shot('event-write-read-outage')
    page.unroute(event_list_url);page.locator('#event-write-retry').click();expect(page.locator('#event-write-receipt')).to_be_hidden();expect(card).to_contain_text('ثبت‌نام بسته');after=next(x for x in api('manage/list',{})['events'] if x['id']==eid);assert after['version']==e['version']+1 and after['registration_status']=='closed' and len(changes)==prior+1;check(db+' committed event lifecycle receipt survives read outage and retry is read-only',True)
    # Lose the mutation response itself, not just a subsequent list request.
    def action_url(value):return urllib.parse.parse_qs(urllib.parse.urlsplit(value).query).get('route')==['manage/action']
    committed=[]
    def lose_action(route):
        assert not committed
        # The synthetic vhost is resolved only by Chromium, not Route.fetch's separate client.
        import http.client,ssl
        target=urllib.parse.urlsplit(route.request.url)
        assert target.scheme=='https' and (target.hostname=='localhost' or target.hostname.endswith('.qa.invalid'))
        headers={k:v for k,v in route.request.all_headers().items() if k.lower() not in ('host','content-length','connection','accept-encoding')};headers['Host']=target.netloc
        conn=http.client.HTTPSConnection('127.0.0.1',target.port,context=ssl._create_unverified_context(),timeout=20)
        try:
            conn.request('POST',target.path+'?'+target.query,body=route.request.post_data_buffer,headers=headers)
            response=conn.getresponse();raw=response.read();assert response.status==200;committed.append(json.loads(raw))
        finally:conn.close()
        route.abort('failed')
    page.route(action_url,lose_action);prior=len(changes)
    card.locator('details > summary').first.click();card.get_by_text('تنظیم جداگانه انتشار و ثبت‌نام',exact=True).click();page.once('dialog',lambda dialog:dialog.accept());card.get_by_role('button',name='باز کردن ثبت‌نام',exact=True).click()
    expect(page.locator('#event-pending')).to_be_visible();expect(page.locator('#event-pending-check')).to_be_focused();expect(page.locator('#new')).to_be_disabled();key=page.locator('#event-pending-key').input_value();assert len(key)==32 and len(committed)==1
    shot('event-mutation-response-lost');page.unroute(action_url)
    # A new tab has no original in-memory request state and can see the server marker.
    recovered=ctx.new_page();recovered.goto(page.url);expect(recovered.locator('#event-pending-key')).to_have_value(key);expect(recovered.locator('#new')).to_be_disabled();recovered.close()
    page.reload();expect(page.locator('#event-pending-key')).to_have_value(key);page.locator('#event-pending-check').click();expect(page.locator('#event-pending')).to_be_hidden();expect(card).to_contain_text('ثبت‌نام باز');assert len(changes)==prior+1
    check(db+' actual lifecycle write committed but response lost; new tab and reload recover exact receipt without repeated write',len(committed)==1 and api('manage/receipt',{'key':key})['recorded'] is True);shot('event-exact-receipt-recovered')
    # When no command reached the server, reading the list cannot establish non-commit.
    delayed=[]
    def miss_action(route):delayed.append(route.request.post_data_json);route.abort('failed')
    page.route(action_url,miss_action);card.locator('details > summary').first.click();card.get_by_text('تنظیم جداگانه انتشار و ثبت‌نام',exact=True).click();page.once('dialog',lambda dialog:dialog.accept());card.get_by_role('button',name='بستن ثبت‌نام',exact=True).click();expect(page.locator('#event-pending')).to_be_visible();page.unroute(action_url)
    marker=api('manage/pending',{})['pending'];assert len(marker['digest'])==64
    altered=dict(delayed[0],action='open')
    mismatch=page.evaluate('''async body=>{const s=await fetch('api/session').then(r=>r.json());return (await fetch('api/manage/action',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrf},body:JSON.stringify(body)})).status;}''',altered);assert mismatch==409 and api('manage/pending',{})['pending']==marker
    check(db+' exact pre-registered management request rejects changed content with same key and version',True)
    page.locator('#event-pending-check').click();expect(page.locator('#note')).to_contain_text('هنوز رسید قطعی');expect(page.locator('#new')).to_be_disabled();expect(card).to_contain_text('ثبت‌نام باز');shot('event-unresolved-no-receipt')
    page.locator('#event-pending-details > summary').click();page.once('dialog',lambda dialog:dialog.accept());page.locator('#event-pending-fence').click();expect(page.locator('#event-pending')).to_be_hidden();expect(page.locator('#new')).to_be_enabled();assert len(delayed)==1
    late=page.evaluate('''async body=>{const s=await fetch('api/session').then(r=>r.json());return (await fetch('api/manage/action',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrf},body:JSON.stringify(body)})).status;}''',delayed[0]);assert late==409
    check(db+' missing receipt remains unresolved until durable fence; delayed original rejected',api('manage/receipt',{'key':delayed[0]['receipt_key']})['fenced'] is True and next(x for x in api('manage/list',{})['events'] if x['id']==eid)['registration_status']=='open')
    e=next(x for x in api('manage/list',{})['events'] if x['title']=='رویداد آزمایشی ساده');eid=e['id'];shortcuts={name:page.locator('#cards a.event-shortcut').filter(has_text=label).get_attribute('href') for name,label in [('registration','ثبت‌نام‌ها'),('reports','گزارش فروش'),('staff','پذیرش')]};check(db+' event card carries exact event selection into operational shortcuts',all(h and h.endswith('#event='+eid) for h in shortcuts.values()))
    # REP-01/03: genuine empty event and zero ledger, before the existing first reservation.
    empty_report=api('report/summary',{'event':eid})
    assert empty_report['capacity']==30 and empty_report['available']==30
    assert all(empty_report[k]==0 for k in ('confirmed_people','held_people','paid_people','free_people','invited_people','confirmed_bookings','held_bookings','admitted_people','remaining_people'))
    assert empty_report['absent_people'] is None and empty_report['finance'] is not None
    assert all(empty_report['finance'][k]=='0' for k in ('sales_irr','receipts_irr','refunds_irr','net_irr'))
    page.goto(urllib.parse.urljoin(url,shortcuts['reports']));expect(page.locator('#report')).to_be_visible();expect(page.locator('#event')).to_have_value(eid)
    def metric_value(root,label):
        return page.locator('#'+root+' .report-metric').filter(has=page.get_by_text(label,exact=True)).locator('strong')
    expect(metric_value('capacity','ظرفیت کل')).to_have_text('۳۰')
    expect(metric_value('capacity','نفرات قطعی')).to_have_text('۰')
    expect(metric_value('capacity','ظرفیت آزاد')).to_have_text('۳۰')
    expect(metric_value('attendance','حاضر')).to_have_text('۰')
    expect(metric_value('attendance','غایب پس از پایان')).to_have_text('—')
    expect(metric_value('attendance','نرخ حضور')).to_have_text('—')
    expect(page.locator('#finance .report-net strong')).to_have_text('۰')
    for width in (390,1440):
        prior=page.viewport_size;page.set_viewport_size({'width':width,'height':900})
        page.locator('#finance-panel').scroll_into_view_if_needed()
        assert page.evaluate('document.documentElement.scrollWidth<=innerWidth+1')
        if evidence is not None:page.screenshot(path=str(evidence/(db+'-report-zero-ledger-'+str(width)+'.png')),animations='disabled')
        page.set_viewport_size(prior)
    check(db+' REP-01/03 actual empty event displays zero capacity usage and zero ledger, undefined absence and rate',True)
    cat=api('registration/catalog',{'event':eid});hold=api('hold',{'event':eid,'type':cat['types'][0]['id'],'first':'نمونه','last':'آزمایشی','phone':None,'source':'in_person','quantity':2,'key':uuid.uuid4().hex});res=hold['reservation_id'];api('confirm',{'event':eid,'reservation':res,'amount_irr':'13000000','method':'cash','reference':None,'key':uuid.uuid4().hex});ticket=api('ticket/retrieve',{'event':eid,'reservation':res});token=ticket['token']
    for name in ('registration','reports','users','brand','maintenance'):
        page.goto(urllib.parse.urljoin(url,shortcuts[name]) if name in shortcuts else asset(name+'.html'));expect(page.locator('body')).to_have_class(re.compile(r'\bproduct-auth\b'))
        if name in ('registration','reports'):
            expect(page.locator('#event')).to_have_value(eid)
            if name=='reports':
                expect(page.locator('#report')).to_be_visible();expect(page.locator('#refresh')).to_be_hidden();expect(page.locator('#event-title')).to_have_text('رویداد آزمایشی ساده · برنامه‌ریزی‌شده');expect(page.locator('.quantity-control')).to_have_count(0);expect(page.locator('#finance .report-net')).to_be_visible();report_exports(page,True)
            else:
                expect(page.locator('#hold')).to_be_visible();expect(page.locator('#reservations')).to_be_visible()
                page.locator('#first').fill('رزرو');page.locator('#last').fill('میان‌بر');page.locator('#quantity').fill('2');page.locator('#source').select_option('in_person');page.locator('#submit-hold').click();expect(page.locator('#quantity')).to_have_value('۱');expect(page.locator('#recent-reservation-action')).to_have_text('ادامه برای تأیید همین رزرو');page.locator('#recent-reservation-action').click();expect(page.locator('#confirm')).to_be_visible();expect(page.locator('#confirm-person')).to_contain_text('رزرو میان‌بر');expect(page.locator('#received')).to_have_value('');expect(page.locator('#submit-confirm')).to_be_disabled();page.locator('#received-full').click();expect(page.locator('#received')).to_have_value('1300000');expect(page.locator('#ack')).not_to_be_checked();expect(page.locator('#submit-confirm')).to_be_disabled();page.locator('#method').select_option('cash');page.locator('#ack').check();page.locator('#received').fill('1300000.1');expect(page.locator('#ack')).not_to_be_checked();expect(page.locator('#submit-confirm')).to_be_disabled();page.locator('#received-full').click();page.locator('#ack').check();shot('payment-confirm')
                registration_page_route=lambda u:urllib.parse.urlsplit(u).path.endswith('/api/registration/page') or urllib.parse.parse_qs(urllib.parse.urlsplit(u).query).get('route')==['registration/page']
                confirm_requests=[]
                def count_confirmation(req):
                    if req.method=='POST' and (urllib.parse.urlsplit(req.url).path.endswith('/api/confirm') or urllib.parse.parse_qs(urllib.parse.urlsplit(req.url).query).get('route')==['confirm']):confirm_requests.append(1)
                page.on('request',count_confirmation);page.route(registration_page_route,lambda route:route.abort('failed'));page.locator('#submit-confirm').click()
                expect(page.locator('#recent-reservation-action')).to_have_text('نمایش بلیت همین رزرو');expect(page.locator('#note')).to_contain_text('تأیید رزرو و صدور بلیت توسط سرور ثبت شد');expect(page.locator('#registration-read-issue')).to_be_visible();expect(page.locator('#registration-read-retry')).to_be_enabled();assert confirm_requests==[1];shot('registration-committed-read-outage')
                page.unroute(registration_page_route);page.locator('#registration-read-retry').click();expect(page.locator('#registration-read-issue')).to_be_hidden();expect(page.locator('#rows .reservation-row').filter(has_text='رزرو میان‌بر')).to_contain_text('تأییدشده');expect(page.locator('#note')).to_contain_text('تأیید رزرو و صدور بلیت توسط سرور ثبت شد');assert confirm_requests==[1];check(db+' registration confirmation receipt survives read outage and recovery sends no second confirmation',True);page.remove_listener('request',count_confirmation)
                page.locator('#recent-reservation-action').click();expect(page.locator('#ticket-card')).to_be_visible();check(db+' actual hold confirm and exact ticket shortcut, explicit amount and acknowledgment',True);shot('registration-ticket');page.locator('#ticket-close').click();page.locator('#jump-sale').click()
                expect(page.locator('#sale-options')).not_to_have_attribute('open','')
                page.locator('#first').fill('پیش‌نویس محفوظ');page.locator('#jump-search').click();expect(page.locator('#search-query')).to_be_focused();expect(page.locator('#hold')).to_be_hidden();page.locator('#jump-sale').click();expect(page.locator('#hold')).to_be_visible();expect(page.locator('#first')).to_have_value('پیش‌نویس محفوظ');page.locator('#first').fill('');page.locator('#jump-search').click();expect(page.locator('#hold')).to_be_hidden();check(db+' task switch preserves draft and hides sale when searching',True)
                page.locator('#jump-sale').click();page.locator('#first').fill('پیش‌نویس جست‌وجو');page.locator('#search-query').fill('نمونه آزمایشی');page.locator('#reservation-search').get_by_role('button',name='جست‌وجو',exact=True).click();expect(page.locator('#rows .reservation-row')).to_have_count(1);expect(page.locator('#rows')).to_contain_text('نمونه آزمایشی');expect(page.locator('#hold')).to_be_hidden();expect(page.locator('#search-result')).to_be_focused();page.locator('#jump-sale').click();expect(page.locator('#first')).to_have_value('پیش‌نویس جست‌وجو');page.locator('#first').fill('');page.locator('#jump-search').click();check(db+' direct search focuses results and preserves collapsed sale draft',True)
                page.locator('#search-query').fill('نام ناموجود');page.locator('#reservation-search').get_by_role('button',name='جست‌وجو',exact=True).click();expect(page.locator('#rows')).to_contain_text('رزروی با این جست‌وجو پیدا نشد.')
                page.locator('#clear-search').click();expect(page.locator('#rows .reservation-row')).to_have_count(2);check(db+' complete event search and no-result recovery',True)
                page.locator('#jump-sale').click();page.locator('#first').fill('پیش‌نویس هنگام خطا');prior_note=page.locator('#note').text_content();page.locator('#search-query').fill('نمونه آزمایشی');page.route(registration_page_route,lambda route:route.fulfill(status=200,content_type='application/json',body='{}'));page.locator('#reservation-search').get_by_role('button',name='جست‌وجو',exact=True).click();expect(page.locator('#registration-read-issue')).to_be_visible();expect(page.locator('#search-query')).to_have_value('نمونه آزمایشی');expect(page.locator('#rows .reservation-row')).to_have_count(0);expect(page.locator('#registration-read-retry')).to_be_focused();assert page.locator('#note').text_content()==prior_note;shot('registration-search-read-error');page.unroute(registration_page_route);page.locator('#registration-read-retry').click();expect(page.locator('#rows .reservation-row')).to_have_count(1);expect(page.locator('#registration-read-issue')).to_be_hidden();expect(page.locator('#search-result')).to_be_focused();assert page.locator('#note').text_content()==prior_note;check(db+' REG-05 scoped list feedback preserves unrelated note after recovery',True);shot('registration-search-read-recovered');page.locator('#jump-sale').click();expect(page.locator('#first')).to_have_value('پیش‌نویس هنگام خطا');page.locator('#first').fill('');page.locator('#jump-search').click();page.locator('#clear-search').click();expect(page.locator('#rows .reservation-row')).to_have_count(2);check(db+' malformed list fails closed, exact search read retry preserves sale draft',True)
                page.locator('#recent-registration-panel > summary').click();page.locator('#recent-registration-load').click();expect(page.locator('#recent-registration-rows')).to_contain_text('رزرو میان‌بر');expect(page.locator('#recent-registration-rows')).to_contain_text('تأیید رزرو');group=page.locator('#recent-registration-rows .recent-reservation').filter(has_text='رزرو میان‌بر');expect(group).to_have_count(1);expect(group.locator('li')).to_have_count(2);group.locator('summary').click();expect(group.locator('li').first).to_be_visible();expect(page.locator('#recent-registration-status')).to_contain_text('حداکثر ۱۰ عملیات در ۷ روز');check(db+' bounded receipt history groups each reservation without losing hold and confirm operations',True);shot('registration-recent-receipts');page.locator('#recent-registration-panel > summary').click()
                resumed=ctx.new_page();resumed.goto(urllib.parse.urljoin(url,shortcuts['registration']));expect(resumed.locator('#event')).to_have_value(eid);resumed.locator('#recent-registration-panel > summary').click();resumed.locator('#recent-registration-load').click();expect(resumed.locator('#recent-registration-rows')).to_contain_text('رزرو میان‌بر');expect(resumed.locator('#recent-registration-rows')).to_contain_text('تأیید رزرو');check(db+' fresh tab retrieves committed registration history from server',True);resumed.close()
                qr=page.evaluate("""token=>{const matrix=window.SoknaQrCode.matrix(token);const c=document.createElement('canvas'),n=matrix.length,scale=8;c.width=c.height=(n+8)*scale;const g=c.getContext('2d');g.fillStyle='white';g.fillRect(0,0,c.width,c.height);g.fillStyle='black';matrix.forEach((row,y)=>row.forEach((v,x)=>{if(v)g.fillRect((x+4)*scale,(y+4)*scale,scale,scale)}));return c.toDataURL('image/png')}""",token)
                bad_qr=page.evaluate("""()=>{const matrix=window.SoknaQrCode.matrix('INVITATION');const c=document.createElement('canvas'),n=matrix.length,scale=8;c.width=c.height=(n+8)*scale;const g=c.getContext('2d');g.fillStyle='white';g.fillRect(0,0,c.width,c.height);g.fillStyle='black';matrix.forEach((row,y)=>row.forEach((v,x)=>{if(v)g.fillRect((x+4)*scale,(y+4)*scale,scale,scale)}));return c.toDataURL('image/png')}""")
        if name=='brand':expect(page.locator('#brand-form')).to_be_visible();expect(page.locator('#brand-reload')).to_be_hidden();expect(page.locator('#brand-name')).to_have_value(cfg['brand']);expect(page.locator('#brand-note')).to_be_hidden()
        if name=='users':
            expect(page.locator('#work')).to_be_visible();expect(page.locator('#note')).to_be_hidden();expect(page.locator('#refresh')).to_be_hidden();expect(page.locator('#rows')).to_contain_text('مدیر نصب سامانه');check(db+' manager role label is Persian',True)
        if name=='maintenance':
            expect(page.locator('#offsite-panel')).to_be_visible();expect(page.locator('#worker-info')).not_to_have_text('');page.wait_for_function("window.SoknaPage.current().state()==='ready'");expect(page.locator('#refresh-health')).to_be_hidden();expect(page.locator('#maintenance-independent')).not_to_have_attribute('open','');check(db+' G02 authenticated maintenance loads status automatically with advanced routes collapsed',True)
            for vw in (390,1440):
                original_view=page.viewport_size;page.set_viewport_size({'width':vw,'height':900});check(db+' G02 backup input bounded '+str(vw),page.locator('#backup [name=username]').evaluate('(e)=>e.clientWidth>=100&&e.clientWidth<=650&&document.documentElement.scrollWidth<=innerWidth+1'));page.set_viewport_size(original_view)
            # All controls navigate to existing authorized tasks; none invokes a write.
            jumps=page.locator('#maintenance-task-jump');expect(jumps).to_be_visible();jump_requests=[]
            def trace_jump(req):
                if req.method=='POST':jump_requests.append(req.url)
            page.on('request',trace_jump)
            try:
                for target in ('maintenance-backup-title','maintenance-updates-title','support-title','maintenance-independent-summary'):
                    jumps.locator('[data-maintenance-target="'+target+'"]').click();heading=page.locator('#'+target);expect(heading).to_be_focused()
                    page.wait_for_function("e=>{const r=e.getBoundingClientRect(),h=document.querySelector('.product-admin .topbar');return r.top>=(h?h.getBoundingClientRect().bottom:0)-1&&r.bottom<=innerHeight+1}",arg=heading.element_handle())
                expect(page.locator('#maintenance-independent')).to_have_attribute('open','');assert not jump_requests,jump_requests
                page.locator('#maintenance-independent-summary').click();expect(page.locator('#maintenance-independent')).not_to_have_attribute('open','')
            finally:page.remove_listener('request',trace_jump)
            check(db+' maintenance authorized task shortcuts are visible, focused and navigation only',True)
        shot(name)
        if name=='maintenance':
            route_status=lambda u:urllib.parse.parse_qs(urllib.parse.urlsplit(u).query).get('route')==['maintenance/status'] or urllib.parse.urlsplit(u).path.endswith('/api/maintenance/status')
            page.route(route_status,lambda r:r.abort('failed'));page.reload();expect(page.locator('#refresh-health')).to_be_visible();expect(page.locator('#refresh-health')).to_be_enabled();expect(page.locator('#offsite-form')).to_be_hidden();expect(page.locator('#health-result')).to_contain_text('ناموفق بود');shot('maintenance-status-failed');page.unroute(route_status);page.locator('#refresh-health').click();expect(page.locator('#refresh-health')).to_be_hidden();expect(page.locator('#health-result')).to_have_text('وضعیت به‌روز شد.');check(db+' G02 status failure closes attestation and read-only retry restores healthy view',True);shot('maintenance-status-recovered')
    page.goto(urllib.parse.urljoin(url,shortcuts['staff']));expect(page.locator('#work')).to_be_visible();expect(page.locator('#event')).to_have_value(eid);previews=[];admissions=[]
    def scanreq(r):
        route=urllib.parse.parse_qs(urllib.parse.urlsplit(r.url).query).get('route',[''])[0]
        if route=='qr/preview' and r.method=='POST':previews.append(1)
        if route=='qr/admit' and r.method=='POST':admissions.append(1)
    def manual_source(q):
        if q.locator('#result').is_visible():q.locator('#next-manual').click()
        if not q.locator('#scan-alternatives').evaluate('(e)=>e.open'):q.locator('#scan-alternatives > summary').click()
        if not q.locator('#manual-qr').evaluate('(e)=>e.open'):q.locator('#manual-qr > summary').click()
        expect(q.locator('#token')).to_be_visible()
    expect(page.locator('#token')).to_be_hidden();expect(page.locator('#scan button[type=submit]')).to_be_hidden();expect(page.locator('#camera')).to_be_visible();check(db+' camera is the default with no unknown manual code',True);shot('staff-ready')
    page.on('request',scanreq)
    # Browser media errors are synthetic; the installed UI and all admission APIs are real.
    for media_error,message in [('NotAllowedError','مجوز دوربین داده نشده است'),('NotFoundError','دوربینی در این دستگاه پیدا نشد'),('NotReadableError','دوربین اکنون قابل استفاده نیست')]:
        page.evaluate("""name=>{Object.defineProperty(navigator.mediaDevices,'getUserMedia',{value:async()=>{throw new DOMException('QA media failure',name)},configurable:true});}""",media_error)
        page.locator('#camera').click();expect(page.locator('#scan-note')).to_contain_text(message);expect(page.locator('#camera-frame')).to_be_hidden();expect(page.locator('#camera-stop')).to_be_hidden();expect(page.locator('#qr-image')).to_be_focused();expect(page.locator('#token')).to_be_hidden();expect(page.locator('#result')).to_be_hidden();expect(page.locator('#event')).to_have_value(eid)
        check(db+' ADM-01 '+media_error+' preserves event and opens image fallback without admission or preview',not previews and not admissions);shot('staff-'+media_error.lower())
    # A permission prompt that never settles must hit the bounded startup timeout.
    page.evaluate("""()=>{const real=window.setTimeout.bind(window);window.__qaRealSetTimeout=window.setTimeout;window.setTimeout=(fn,ms,...args)=>real(fn,ms===30000?20:ms,...args);Object.defineProperty(navigator.mediaDevices,'getUserMedia',{value:()=>new Promise(()=>{}),configurable:true});}""")
    page.locator('#camera').click();expect(page.locator('#scan-note')).to_contain_text('دوربین آماده نشد',timeout=5000);expect(page.locator('#camera-frame')).to_be_hidden();expect(page.locator('#qr-image')).to_be_focused()
    check(db+' ADM-01 camera startup timeout releases UI to local image fallback without admission',not previews and not admissions)
    page.evaluate("window.setTimeout=window.__qaRealSetTimeout;delete window.__qaRealSetTimeout")
    # A live but unreadable stream must hit the bounded scan timeout and stop its track.
    page.evaluate("""()=>{const real=window.setTimeout.bind(window);window.__qaRealSetTimeout=window.setTimeout;window.setTimeout=(fn,ms,...args)=>real(fn,ms===30000?1200:ms,...args);Object.defineProperty(window,'BarcodeDetector',{value:undefined,configurable:true});const c=document.createElement('canvas');c.width=640;c.height=480;const g=c.getContext('2d');g.fillStyle='white';g.fillRect(0,0,640,480);const stream=c.captureStream(10);window.__qaTimeoutTrack=stream.getVideoTracks()[0];Object.defineProperty(navigator.mediaDevices,'getUserMedia',{value:async()=>stream,configurable:true});}""")
    page.locator('#camera').click();expect(page.locator('#camera-video')).to_be_visible(timeout=5000);expect(page.locator('#scan-note')).to_contain_text('در ۳۰ ثانیه QR بلیت خوانده نشد',timeout=7000);expect(page.locator('#camera-frame')).to_be_hidden();expect(page.locator('#qr-image')).to_be_focused()
    assert page.evaluate("window.__qaTimeoutTrack.readyState==='ended'")
    check(db+' ADM-01 scan timeout stops unreadable camera stream and offers local fallback without admission',not previews and not admissions)
    page.evaluate("window.setTimeout=window.__qaRealSetTimeout;delete window.__qaRealSetTimeout")
    page.evaluate("""async data=>{Object.defineProperty(window,'BarcodeDetector',{value:undefined,configurable:true});const img=new Image();img.src=data;await img.decode();const c=document.createElement('canvas');c.width=640;c.height=480;const g=c.getContext('2d');g.imageSmoothingEnabled=false;window.__qaShowQr=false;window.__qaConstraints=null;const draw=()=>{g.fillStyle='white';g.fillRect(0,0,640,480);if(window.__qaShowQr)g.drawImage(img,160,80,320,320)};draw();window.__qaCanvas=c;Object.defineProperty(navigator.mediaDevices,'getUserMedia',{value:async constraints=>{window.__qaConstraints=constraints;const stream=c.captureStream(10);window.__qaTrack=stream.getVideoTracks()[0];window.__qaTimer=setInterval(draw,100);return stream},configurable:true})}""",qr)
    expect(page.locator('#event-info')).to_be_hidden();expect(page.locator('#scan-intro')).to_be_visible();page.locator('#camera').click();expect(page.locator('#scan-intro')).to_be_hidden();expect(page.locator('#camera-video')).to_be_visible();expect(page.locator('#camera-frame')).to_be_visible();expect(page.locator('#camera-stop')).to_be_focused();check(db+' camera stop is visible before live preview',page.locator('#camera-stop').evaluate("e=>!!(e.compareDocumentPosition(document.getElementById('camera-frame')) & Node.DOCUMENT_POSITION_FOLLOWING) && e.getBoundingClientRect().bottom<=document.getElementById('camera-frame').getBoundingClientRect().top+1"));check(db+' usable camera view height and width',page.locator('#camera-frame').evaluate('(e)=>e.clientHeight>=260&&e.clientWidth>=250'));check(db+' camera requests rear-facing environment preference with microphone disabled',page.evaluate("window.__qaConstraints?.video?.facingMode?.ideal==='environment'&&window.__qaConstraints.audio===false"));shot('staff-camera');page.evaluate('window.__qaShowQr=true');expect(page.locator('#ticket-status')).to_have_text('پذیرش بسته است',timeout=20000);expect(page.locator('#token')).to_have_value('');expect(page.locator('#scan-source')).to_be_hidden();check(db+' actual jsQR video frame previews once without admission or manual field',len(previews)==1 and not admissions and page.evaluate("window.__qaTrack.readyState==='ended'"));page.evaluate('clearInterval(window.__qaTimer)');expect(page.locator('#admit')).to_be_hidden()
    # The fallback reads the real displayed QR image locally and requests only server preview.
    import base64
    # ADM-01: lost read after decoding the actual image; repeat only the original preview.
    def preview_url(value):return urllib.parse.parse_qs(urllib.parse.urlsplit(value).query).get('route')==['qr/preview']
    image_reads=[]
    def lose_image_preview(route):
        image_reads.append(route.request.post_data_json)
        if len(image_reads)==1:route.abort('failed')
        else:route.continue_()
    page.route(preview_url,lose_image_preview)
    page.locator('#next-manual').click();expect(page.locator('#qr-image')).to_be_focused();expect(page.locator('#token')).to_be_hidden()
    page.locator('#qr-image').set_input_files({'name':'ticket.png','mimeType':'image/png','buffer':base64.b64decode(qr.split(',',1)[1])})
    expect(page.locator('#preview-retry')).to_be_visible(timeout=20000);expect(page.locator('#preview-retry')).to_be_focused();expect(page.locator('#result')).to_be_hidden();expect(page.locator('#admit')).to_be_hidden()
    expect(page.locator('#scan-note')).to_contain_text('هیچ ورودی ثبت نشده است');assert len(image_reads)==1 and not admissions
    shot('staff-image-read-error')
    page.locator('#preview-retry').click();expect(page.locator('#result')).to_be_visible(timeout=20000);expect(page.locator('#ticket-status')).to_have_text('پذیرش بسته است')
    expect(page.locator('#result-heading')).to_be_focused();expect(page.locator('#preview-retry')).to_be_hidden();expect(page.locator('#token')).to_have_value('')
    assert len(image_reads)==2 and image_reads[0]==image_reads[1] and image_reads[0]['event']==eid and not admissions
    assert page.evaluate("(t)=>!JSON.stringify({...sessionStorage,...localStorage}).includes(t)",image_reads[0]['token'])
    page.unroute(preview_url);check(db+' ADM-01 decoded image read failure retries exact private ticket without admission',len(previews)==3);shot('staff-image-result')
    # A readable but unrelated invitation QR is rejected locally; it never reaches admission APIs.
    before_bad_preview=len(previews);before_bad_admission=len(admissions)
    page.evaluate("""async data=>{const img=new Image();img.src=data;await img.decode();const c=document.createElement('canvas');c.width=640;c.height=480;const g=c.getContext('2d');g.imageSmoothingEnabled=false;const draw=()=>{g.fillStyle='white';g.fillRect(0,0,640,480);g.drawImage(img,160,80,320,320)};draw();const stream=c.captureStream(10);window.__qaBadTrack=stream.getVideoTracks()[0];window.__qaBadTimer=setInterval(draw,100);Object.defineProperty(navigator.mediaDevices,'getUserMedia',{value:async()=>stream,configurable:true});}""",bad_qr)
    page.locator('#next-scan').click();expect(page.locator('#scan-note')).to_contain_text('این QR متعلق به بلیت سکنا نیست',timeout=20000);expect(page.locator('#camera-frame')).to_be_hidden();expect(page.locator('#qr-image')).to_be_focused();assert page.evaluate("window.__qaBadTrack.readyState==='ended'");page.evaluate('clearInterval(window.__qaBadTimer)')
    check(db+' ADM-01 unrelated QR is rejected before server preview and admission',len(previews)==before_bad_preview and len(admissions)==before_bad_admission)
    # Guest lookup is a separate read-only admission path; preview remains distinct from accepting entry.
    page.locator('#guest-search-panel summary').click();page.locator('#guest-query').fill('نمونه');page.locator('#guest-search').click()
    expect(page.locator('#guest-search-status')).to_contain_text('مهمان موردنظر را برای بررسی اعتبار بلیت انتخاب کنید.')
    expect(page.locator('#guest-search-rows').get_by_role('button')).to_have_count(1)
    guest_row=page.locator('#guest-search-rows').get_by_role('button').first
    expect(guest_row).to_contain_text('نمونه آزمایشی')
    assert '+989' not in guest_row.inner_text() and '@' not in guest_row.inner_text()
    before_guest_admissions=len(admissions);guest_row.click()
    expect(page.locator('#result')).to_be_visible();expect(page.locator('#admit')).to_be_visible();expect(page.locator('#remaining')).to_contain_text('۲')
    assert len(admissions)==before_guest_admissions
    check(db+' ADM-02 guest name search returns only scoped candidate and read-only preview before explicit admission',len(admissions)==before_guest_admissions)
    page.locator('#next-search').click();page.locator('#guest-query').fill('عبارت ناموجود 236');page.locator('#guest-search').click()
    expect(page.locator('#guest-search-status')).to_contain_text('بلیت معتبری با این عبارت پیدا نشد.')
    expect(page.locator('#guest-search-rows').get_by_role('button')).to_have_count(0)
    check(db+' ADM-02 unmatched guest search returns no candidate and never creates admission',len(admissions)==before_guest_admissions)
    manual_source(page);page.locator('#token').fill('a'*64);page.locator('#scan button[type=submit]').click();expect(page.locator('#ticket-status')).to_have_text('نامعتبر');expect(page.locator('#ticket-counts')).to_be_hidden();check(db+' manual invalid ticket remains available in explicit fallback',len(previews)==4 and not admissions);shot('staff');page.locator('#next-manual').click();expect(page.locator('#result')).to_be_hidden();expect(page.locator('#qr-image')).to_be_focused();expect(page.locator('#token')).to_have_value('');check(db+' next fallback clears previous result without sending another request',len(previews)==4 and not admissions);manual_source(page)
    # Keep the original reservation for the independent refund scenario. Exercise the
    # second real UI-created group after explicitly preparing an open admission window
    # in the disposable browser DB only. Never change host/owner data or runtime gates.
    import os,subprocess
    assert os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('SOKNA_DISPOSABLE_DB')=='YES'
    groups=api('registration/page',{'event':eid,'after':None,'limit':20})['rows']
    group=next(r for r in groups if r['first']=='رزرو' and r['last']=='میان‌بر')
    assert group['quantity']==2 and group['status']=='confirmed'
    group_token=api('ticket/retrieve',{'event':eid,'reservation':group['id']})['token']
    if admission_fixture is not None:
        admission_fixture(db,cfg,eid)
    else:
        assert db in ('sz_v3_browser_direct','sz_v3_browser_rewrite') and cfg['db_name']==db and cfg['db_host']=='127.0.0.1' and cfg['db_user']=='sz_qa'
        change_window="""$c=json_decode(stream_get_contents(STDIN),true,16,JSON_THROW_ON_ERROR);
        if(!in_array($c['db_name'],['sz_v3_browser_direct','sz_v3_browser_rewrite'],true)||$c['db_host']!=='127.0.0.1'||$c['db_user']!=='sz_qa')exit(2);
        $p=new PDO('mysql:host=127.0.0.1;port='.(int)$c['db_port'].';dbname='.$c['db_name'].';charset=utf8mb4',$c['db_user'],$c['db_password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $s=$p->prepare('UPDATE events SET admission_from=UTC_TIMESTAMP(6)-INTERVAL 1 MINUTE WHERE id=? AND starts_at>UTC_TIMESTAMP(6) AND admission_to>UTC_TIMESTAMP(6)');$s->execute([$c['event']]);if($s->rowCount()!==1)exit(3);"""
        subprocess.run(['php','-r',change_window],input=json.dumps({k:cfg[k] for k in ('db_name','db_host','db_port','db_user','db_password')}|{'event':eid}),text=True,check=True,capture_output=True,timeout=10)
    page.locator('#scan button[type=submit]').click();expect(page.locator('#token')).to_have_attribute('aria-invalid','true');expect(page.locator('#token')).to_be_focused()
    check(db+' empty manual ticket focuses the invalid field without a request',len(previews)==4 and not admissions)
    # Inject a single read-only connection failure, not a synthetic success or mutation.
    page.route(preview_url,lambda route:route.abort('failed'))
    page.locator('#token').fill(group_token);page.locator('#scan button[type=submit]').click()
    expect(page.locator('#scan-note')).to_contain_text('پاسخ معتبر از سرور دریافت نشد')
    expect(page.locator('#scan')).to_have_attribute('aria-busy','false');expect(page.locator('#result')).to_be_hidden()
    page.unroute(preview_url)
    check(db+' failed preview displays error and no admission or stale result',not admissions)
    expect(page.locator('#preview-retry')).to_be_focused();page.locator('#preview-retry').click();expect(page.locator('#ticket-status')).to_have_text('معتبر')
    expect(page.locator('#result-heading')).to_be_focused();expect(page.locator('#token')).not_to_have_attribute('aria-invalid','true');expect(page.locator('#remaining-limit')).to_have_text('۲');expect(page.locator('#qty')).to_have_attribute('aria-describedby','remaining-help');check(db+' explicit admission limit matches server count',True)
    page.locator('#qty').fill('3');page.locator('#admit button[type=submit]').click()
    expect(page.locator('#qty')).to_have_attribute('aria-invalid','true');expect(page.locator('#qty')).to_be_focused();check(db+' excessive group input rejected without admission request',not admissions)
    page.locator('#admit-all').click();expect(page.locator('#qty')).to_have_value('۲');expect(page.locator('#qty')).not_to_have_attribute('aria-invalid','true')
    check(db+' fill remaining group size is not an admission',not admissions);shot('staff-group-preview')
    if db=='sz_v3_browser_direct':
        # The installed application commits once. Simulate loss of the response only.
        committed=[]
        def admit_url(value):return urllib.parse.parse_qs(urllib.parse.urlsplit(value).query).get('route')==['qr/admit']
        def lose_admit(route):
            assert not committed
            req=route.request;u=urllib.parse.urlsplit(req.url)
            assert u.scheme=='https' and u.hostname.endswith('.qa.invalid') and u.port
            headers=req.all_headers();headers['host']=u.netloc
            dst=urllib.parse.urlunsplit(('https','127.0.0.1:'+str(u.port),u.path,u.query,''))
            response=route.fetch(url=dst,headers=headers,max_redirects=0,timeout=20000)
            assert response.ok and response.json()['remaining']==0;committed.append(True);route.abort('failed')
        page.route(admit_url,lose_admit);page.locator('#admit button[type=submit]').click()
        expect(page.locator('#admission-pending')).to_be_visible();expect(page.locator('#reconcile')).to_be_focused();expect(page.locator('#admit')).to_be_hidden()
        check(db+' actual lost admission response exposes persistent review before another mutation',committed==[True] and len(admissions)==1);shot('staff-admission-uncertain')
        page.unroute(admit_url);page.reload();expect(page.locator('#admission-pending')).to_be_visible();expect(page.locator('#scan')).to_be_hidden();expect(page.locator('#reconcile')).to_be_focused()
        page.locator('#pending-preview-toggle').click();expect(page.locator('#scan')).to_be_visible();expect(page.locator('#pending-preview-toggle')).to_have_attribute('aria-expanded','true');expect(page.locator('#camera')).to_be_focused();manual_source(page)
        marker=page.evaluate("JSON.stringify({...sessionStorage})");pending_reads=[]
        def lose_pending_preview(route):
            pending_reads.append(route.request.post_data_json)
            if len(pending_reads)==1:route.abort('failed')
            else:route.continue_()
        page.route(preview_url,lose_pending_preview)
        page.locator('#token').fill(group_token);page.locator('#scan button[type=submit]').click()
        expect(page.locator('#preview-retry')).to_be_focused();expect(page.locator('#admission-pending')).to_be_visible();expect(page.locator('#admit')).to_be_hidden()
        page.locator('#preview-retry').click();expect(page.locator('#ticket-status')).to_have_text('استفاده شده');expect(page.locator('#admit')).to_be_hidden();expect(page.locator('#admission-pending')).to_be_visible()
        assert len(pending_reads)==2 and pending_reads[0]==pending_reads[1] and len(admissions)==1 and marker==page.evaluate("JSON.stringify({...sessionStorage})")
        page.unroute(preview_url);check(db+' ADM-02 exact preview retry preserves unresolved admission marker and never repeats mutation',True)
        page.locator('#reconcile').click();expect(page.locator('#admission-pending')).to_be_hidden();expect(page.locator('#camera')).to_be_focused();manual_source(page)
        check(db+' actual admission receipt reconciles after reload without another mutation',len(admissions)==1)
        page.locator('#token').fill(group_token);page.locator('#scan button[type=submit]').click();expect(page.locator('#ticket-status')).to_have_text('استفاده شده');expect(page.locator('#admit')).to_be_hidden()
    else:
        page.locator('#qty').fill('۱');page.locator('#admit button[type=submit]').click();expect(page.locator('#ticket-status')).to_have_text('ورود ثبت شد');expect(page.locator('#guest')).to_contain_text('رزرو میان‌بر');expect(page.locator('#remaining')).to_have_text('۱');expect(page.locator('#admit')).to_be_hidden();expect(page.locator('#result-heading')).to_be_focused();expect(page.locator('#recheck-ticket')).to_be_visible()
        check(db+' partial group admission creates one real mutation and preserves guest identity',len(admissions)==1);shot('staff-group-partial')
        reads=len(previews);page.locator('#recheck-ticket').click();expect(page.locator('#ticket-status')).to_have_text('پذیرش جزئی');expect(page.locator('#remaining-limit')).to_have_text('۱');expect(page.locator('#token')).to_have_value('');expect(page.locator('#recheck-ticket')).to_be_hidden();expect(page.locator('#admit')).to_be_visible();expect(page.locator('#result-heading')).to_be_focused();check(db+' same-ticket continuation makes only one fresh preview and no admission',len(previews)==reads+1 and len(admissions)==1);shot('staff-group-rechecked')
        page.locator('#admit button[type=submit]').click();expect(page.locator('#ticket-status')).to_have_text('ورود ثبت شد');expect(page.locator('#remaining')).to_have_text('۰');expect(page.locator('#admit')).to_be_hidden();expect(page.locator('#recheck-ticket')).to_be_hidden();check(db+' final explicit confirmation consumes only remaining person',len(admissions)==2);shot('staff-group-admitted')
        page.locator('#next-manual').click();expect(page.locator('#qr-image')).to_be_focused();manual_source(page);page.locator('#token').fill(group_token);page.locator('#scan button[type=submit]').click();expect(page.locator('#ticket-status')).to_have_text('استفاده شده');expect(page.locator('#admit')).to_be_hidden()
    expected_admissions=1 if db=='sz_v3_browser_direct' else 2
    check(db+' already admitted group is not admitted again',len(admissions)==expected_admissions);shot('staff-group-used')
    # Fresh tab has no original sessionStorage; rescan reads the real admission ledger without mutation.
    fresh=ctx.new_page();fresh.goto(urllib.parse.urljoin(url,shortcuts['staff']));expect(fresh.locator('#event')).to_have_value(eid);manual_source(fresh);fresh.locator('#token').fill(group_token);fresh.locator('#scan button[type=submit]').click();expect(fresh.locator('#ticket-status')).to_have_text('استفاده شده');expect(fresh.locator('#admission-history')).to_be_visible();check(db+' G04 recent admission history follows operational action',fresh.locator('#next-scan').evaluate("e=>!!(e.compareDocumentPosition(document.getElementById('admission-history')) & Node.DOCUMENT_POSITION_FOLLOWING)"));expect(fresh.locator('#admission-history-rows p')).to_have_count(expected_admissions);expect(fresh.locator('#admission-history-rows p').first).to_contain_text('۲ نفر' if expected_admissions==1 else '۱ نفر');expect(fresh.locator('#total')).to_have_text('۲');expect(fresh.locator('#admitted')).to_have_text('۲');expect(fresh.locator('#remaining')).to_have_text('۰');expect(fresh.locator('#admit')).to_be_hidden();expect(fresh.locator('#recheck-ticket')).to_be_hidden();check(db+' fresh tab reads exact committed group without local marker',len(admissions)==expected_admissions);fresh.evaluate('async()=>{await document.fonts.ready;await new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)));}');check(db+' loaded admission history remains in viewport bounds',fresh.evaluate('document.documentElement.scrollWidth<=innerWidth+1'));
    if evidence is not None:fresh.screenshot(path=str(evidence/(db+'-eux-staff-history-loaded.png')),full_page=True,animations='disabled')
    fresh.close()
    g01_navigation(ctx,url,db,check,evidence,eid)
    # Public catalog with fresh session (no manager cookie).
    public=ctx.browser.new_context(ignore_https_errors=True,viewport=page.viewport_size);p=public.new_page();p.goto(url);expect(p.locator('#public-events')).to_contain_text('رویداد آزمایشی ساده');expect(p.locator('#manage-entry')).to_be_visible();public.close();page.goto(url);expect(page.locator('#public-events')).to_contain_text('رویداد آزمایشی ساده');shot('public');page.goto(asset('events-public.html')+'#'+e['slug']);expect(page.get_by_role('button',name='انتخاب بلیت و ثبت‌نام')).to_be_visible();expect(page.locator('.public-intro')).to_be_hidden();expect(page.locator('#public-events h1')).to_have_text('رویداد آزمایشی ساده');shot('public-detail');page.get_by_role('button',name='انتخاب بلیت و ثبت‌نام').click();check(db+' public detail has direct checkout action',True)

    # Route callback cleanup must retain the direct asset name, without initiating payment.
    page.goto(asset('events-public.html',Authority='QA-SYNTHETIC',Status='OK'))
    expect(page.locator('#public-events')).to_contain_text('رویداد آزمایشی ساده')
    check(db+' direct payment-return cleanup retains public route',urllib.parse.parse_qs(urllib.parse.urlsplit(page.url).query)=={'name':['events-public.html']})
    # Explicit manager cancellation and a decimal-toman refund through the actual forms.
    page.goto(asset('registration.html'));expect(page.locator('#work')).to_be_visible()
    page.locator('#event').select_option(eid);expect(page.locator('#rows .reservation-row')).to_have_count(2)
    page.locator('#jump-search').click()
    row=page.locator('#rows .reservation-row').filter(has_text='نمونه آزمایشی')
    row.locator('.adjust-open').click();expect(page.locator('#adjustment')).to_be_visible();expect(page.locator('#sale-panel')).to_be_hidden();expect(page.locator('#reservations')).to_be_hidden()
    expect(page.locator('#adjust-operation')).to_have_value('');expect(page.locator('#adjust-operation')).to_be_focused();expect(page.locator('#adjust-details')).to_be_hidden();expect(page.locator('#adjust-ack')).to_be_disabled();expect(page.locator('#adjust-submit')).to_be_disabled()
    check(db+' cancellation requires explicit operation, not a preselected destructive action',True);shot('adjustment-choice')
    page.locator('#adjust-operation').select_option('cancel');page.locator('#adjust-reason').fill('آزمایش لغو')
    expect(page.locator('#adjust-submit')).to_be_disabled();page.locator('#adjust-ack').check()
    def adjustment_change_route(url):
        u=urllib.parse.urlsplit(url);return u.path.endswith('/api/adjustment/change') or urllib.parse.parse_qs(u.query).get('route')==['adjustment/change']
    cancel_writes=[]
    # Chromium's synthetic host resolver is not inherited by Playwright's Node HTTP client.
    # A separate page in the same authenticated context uses the actual browser transport.
    cancel_relay=ctx.new_page();cancel_relay.goto(asset('events-public.html'))
    def lose_cancel(route):
        assert not cancel_writes and route.request.method=='POST'
        request=route.request
        headers={k:v for k,v in request.all_headers().items() if k.lower() in ('content-type','x-csrf-token','x-sokna-ui-release')}
        result=cancel_relay.evaluate("""async ({url,headers,body})=>{
            if(new URL(url).origin!==location.origin)throw Error('wrong origin');
            const r=await fetch(url,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',headers,body});
            return {status:r.status,body:await r.json()};
        }""",{'url':request.url,'headers':headers,'body':request.post_data})
        assert result['status']==200,result
        cancel_writes.append(request.post_data_json['key']);route.abort('failed')
    page.route(adjustment_change_route,lose_cancel)
    page.locator('#adjust-submit').click();expect(row).to_contain_text('لغوشده')
    expect(page.locator('#adjustment')).to_be_hidden();expect(page.locator('#adjustment-receipt-result')).to_contain_text('رسید قطعی عملیات لغو');expect(page.locator('#adjustment-receipt-key')).to_have_value(cancel_writes[0])
    page.reload();expect(page.locator('#event')).to_be_visible(timeout=15000);page.locator('#event').select_option(eid);expect(row).to_contain_text('لغوشده')
    row.locator('.adjust-open').click();expect(page.locator('#adjustment-receipt-result')).to_contain_text('رسید قطعی عملیات لغو');expect(page.locator('#adjustment-receipt-key')).to_have_value(cancel_writes[0]);expect(page.locator('#adjustment')).to_be_hidden()
    page.locator('#adjustment-review-release').click();expect(page.locator('#adjustment-review-actions')).to_be_hidden();expect(row).to_contain_text('لغوشده');assert len(cancel_writes)==1;page.unroute(adjustment_change_route,lose_cancel);cancel_relay.close()
    check(db+' durable cancellation receipt survives lost response and reload without repeated mutation',True)
    row.locator('.adjust-open').click();expect(page.locator('#adjustment')).to_be_visible()
    page.locator('#adjust-operation').select_option('refund');expect(page.locator('#adjust-refund')).to_be_visible()
    page.locator('#adjust-full').click();expect(page.locator('#adjust-amount')).to_have_value('1300000');expect(page.locator('#adjust-ack')).not_to_be_checked();page.locator('#adjust-amount').fill('۱۲۳۴۵۰٫۱');page.locator('#adjust-method').select_option('cash')
    page.locator('#adjust-reason').fill('آزمایش ثبت برگشت وجه');expect(page.locator('#adjust-submit')).to_be_disabled()
    changes=[]
    def adjustment_request(r):
        if r.method=='POST' and (urllib.parse.urlsplit(r.url).path.endswith('/api/adjustment/change') or urllib.parse.parse_qs(urllib.parse.urlsplit(r.url).query).get('route')==['adjustment/change']):changes.append(r.post_data_json['key'])
    page.on('request',adjustment_request)
    page.locator('#adjust-amount').fill('0');page.locator('#adjust-ack').check();page.locator('#adjust-submit').click()
    expect(page.locator('#adjust-feedback')).to_contain_text('مبلغ یا روش برگشت وجه معتبر نیست');expect(page.locator('#adjust-amount')).to_be_focused();expect(page.locator('#adjust-amount')).to_have_attribute('aria-invalid','true');expect(page.locator('#adjust-reason')).to_have_value('آزمایش ثبت برگشت وجه')
    check(db+' invalid refund preserves form and focuses correction without sending mutation',not changes);shot('refund-invalid')
    page.locator('#adjust-amount').fill('۱۲۳۴۵۰٫۱');expect(page.locator('#adjust-feedback')).to_be_empty();expect(page.locator('#adjust-ack')).not_to_be_checked()
    shot('refund')
    page.route(registration_page_route,lambda route:route.abort('failed'))
    page.locator('#adjust-ack').check();page.locator('#adjust-submit').click()
    expect(page.locator('#adjustment')).to_be_hidden();expect(page.locator('#note')).to_contain_text('ثبت برگشت وجه انجام شد');expect(page.locator('#registration-read-issue')).to_be_visible();expect(page.locator('#adjustment-receipt-result')).to_contain_text('رسید قطعی عملیات ثبت برگشت وجه');expect(page.locator('#adjustment-receipt-result')).to_contain_text('۱۲۳٬۴۵۰ تومان و ۱ ریال');assert len(changes)==1;expect(page.locator('#adjustment-receipt-key')).to_have_value(changes[0]);shot('adjustment-committed-read-outage')
    page.unroute(registration_page_route);page.locator('#registration-read-retry').click();expect(page.locator('#registration-read-issue')).to_be_hidden();expect(row).to_contain_text('لغوشده');expect(page.locator('#adjustment-receipt-result')).to_contain_text('رسید قطعی عملیات ثبت برگشت وجه');assert len(changes)==1
    check(db+' exact adjustment receipt survives independent list outage without repeated mutation',True);page.remove_listener('request',adjustment_request)
    d=api('adjustment/detail',{'event':eid,'reservation':res})
    check(db+' actual cancellation and Persian decimal-toman refund exactly 1234501 rial',d['finance']['refunded_irr']=='1234501' and d['status']=='cancelled')
    # Contrast and focus on real loaded UI; change presentation only, not saved brand settings.
    brand=api('public/brand')
    contrast=page.evaluate("""brand=>{
      const root=document.documentElement,old=root.dataset.theme,rows=[];
      const lum=hex=>{const c=hex.trim().match(/^#([a-f0-9]{6})$/i);if(!c)throw Error('color '+hex);return [0,2,4].map(i=>parseInt(c[1].slice(i,i+2),16)/255).map(v=>v<=.04045?v/12.92:((v+.055)/1.055)**2.4).reduce((a,v,i)=>a+v*[.2126,.7152,.0722][i],0)};
      for(const theme of ['light','dark'])for(const palette of ['teal','navy','plum','charcoal']){
        root.dataset.theme=theme;window.SoknaBrand.apply({...brand,palette});const style=getComputedStyle(root);
        for(const [fg,bg] of [['brand','surface'],['brand','bg'],['brand','brand-soft'],['brand-strong','surface'],['muted','surface'],['text','surface'],['on-primary','primary']]){
          const a=lum(style.getPropertyValue('--sc-'+fg)),b=lum(style.getPropertyValue('--sc-'+bg));rows.push({theme,palette,fg,bg,ratio:(Math.max(a,b)+.05)/(Math.min(a,b)+.05)});
        }
      }
      root.dataset.theme=old;window.SoknaBrand.apply(brand);return rows;
    }""",brand)
    check(db+' all four brand palettes light and dark main text/link/button token contrast >= 4.5:1',len(contrast)==56 and min(x['ratio'] for x in contrast)>=4.5)
    page.locator('.skip-link').focus()
    check(db+' keyboard skip-link visible on focus',page.evaluate("document.activeElement.classList.contains('skip-link') && getComputedStyle(document.activeElement).clipPath==='none'"))
    page.locator('.skip-link').blur()
    if evidence is not None:(evidence/(db+'-eux-contrast.json')).write_text(json.dumps(contrast,indent=2))
    # Same existing scoped identities, no extra accounts or provider operations.
    def restricted_navigation(p,allowed):
        expected={'reports.html':'گزارش‌ها','staff.html':'پذیرش','registration.html':'ثبت‌نام‌ها'}[allowed]
        visible=lambda: p.locator('.product-nav-link:not([hidden])').evaluate_all("els=>els.map(e=>e.getAttribute('aria-label')).sort()")
        expect(p.locator('.product-sidebar')).not_to_have_attribute('hidden','')
        assert visible()==sorted([expected,'سایت رویدادها'])
        # Direct URLs must preserve the signed-in role's shell, but not mount an unauthorized workspace.
        checks={'registration.html':('#work','#note','مجوز ثبت‌نام و فروش ندارید.','registration/events'),
                'staff.html':('#work','#status','مجوز پذیرش بلیت ندارید.','staff/events'),
                'reports.html':('#work','#note','مجوز مشاهده گزارش ندارید.','report/events'),
                'users.html':('#work','#note','مجوز مدیریت حساب ندارید.','iam/lifecycle/list'),
                'brand.html':('#brand-form','#brand-note','برای دسترسی به تنظیمات هویت','brand/read'),
                'maintenance.html':('[data-maintenance-protected]','#status','مجوز نگهداری ندارید.','maintenance/health'),
                'events.html':('#work','#session-status','', 'manage/list')}
        requests=[]
        def record(req):
            u=urllib.parse.urlsplit(req.url);route=urllib.parse.parse_qs(u.query).get('route',[''])[0]
            if not route and '/api/' in u.path:route=u.path.split('/api/',1)[1]
            if route:requests.append(route)
        p.on('request',record)
        try:
            for name,(workspace,status,message,read) in checks.items():
                if name==allowed:continue
                requests.clear();p.goto(asset(name,**({'manage':'1'} if name=='events.html' else {})))
                expect(p.locator('body')).to_have_class(re.compile(r'\bproduct-auth\b'))
                expect(p.locator(workspace)).not_to_be_visible() if p.locator(workspace).count()==1 else expect(p.locator(workspace+':visible')).to_have_count(0)
                expect(p.locator(status)).to_be_visible()
                if message:expect(p.locator(status)).to_contain_text(message)
                p.wait_for_function("window.SoknaPage.current().state()==='ready'")
                assert read not in requests,(name,requests)
                assert visible()==sorted([expected,'سایت رویدادها']),(name,visible())
                # Neither logout nor return to the permitted workspace requires a fresh login.
                expect(p.locator('.product-sidebar')).not_to_have_attribute('hidden','')
                if name in ('registration.html','staff.html','reports.html','users.html','events.html'):
                    expect(p.locator('#login')).to_be_hidden();expect(p.locator('#logout')).to_be_visible()
                if name in ('brand.html','maintenance.html'):expect(p.locator('#shell-extra-logout')).to_be_visible()
            if p.viewport_size['width']<1024:
                p.locator('.shell-toggle').click();expect(p.locator('.product-nav-link[aria-label="'+expected+'"]')).to_be_visible()
            p.locator('.product-nav-link[aria-label="'+expected+'"]').click();expect(p.locator('#work')).to_be_visible()
            check(db+' G01 restricted role direct destinations keep shell, no unauthorized reads, and permitted return '+allowed,True)
            # The prior role test proved authorization, but did not record the responsive
            # visual/keyboard state of the limited menu. Keep the same real scoped session.
            previous_view=p.viewport_size
            for width,height in [(390,844),(1440,1000)]:
                p.set_viewport_size({'width':width,'height':height});p.wait_for_function("!document.body.classList.contains('product-menu-open')&&document.querySelector('.product-sidebar').inert===matchMedia('(max-width:1023px)').matches")
                for theme_mode in ('light','dark'):
                    for _ in range(3):
                        if p.locator('html').get_attribute('data-theme')==theme_mode:break
                        p.locator('.shell-theme').click()
                    expect(p.locator('html')).to_have_attribute('data-theme',theme_mode)
                    if width<1024:
                        p.locator('.shell-toggle').click();expect(p.locator('.product-sidebar')).to_have_attribute('aria-modal','true');expect(p.locator('.product-nav-link[aria-label="'+expected+'"]')).to_be_focused()
                        assert p.evaluate("document.querySelector('main').inert&&document.querySelector('.topbar').inert")
                    assert visible()==sorted([expected,'سایت رویدادها'])
                    expect(p.locator('.product-nav-link[aria-label="'+expected+'"]')).to_be_visible();expect(p.locator('.product-nav-link[aria-label="'+expected+'"]')).to_have_attribute('aria-current','page')
                    assert p.evaluate("document.documentElement.dir==='rtl'&&document.documentElement.scrollWidth<=innerWidth+1")
                    if evidence is not None:p.screenshot(path=str(evidence/(db+'-g01-scoped-'+allowed.replace('.html','')+'-'+str(width)+'-'+theme_mode+'.png')),animations='disabled')
                    if width<1024:
                        p.locator('.shell-menu-close').focus();p.keyboard.press('Shift+Tab');expect(p.locator('.product-nav-link:not([hidden])').last).to_be_focused();p.keyboard.press('Escape');expect(p.locator('.shell-toggle')).to_be_focused()
                check(db+' G01 restricted responsive theme and keyboard '+allowed+' '+str(width),True)
            # End the already exercised limited session through its ordinary logout control.
            p.set_viewport_size(previous_view);p.locator('#logout').click();expect(p.locator('#login')).to_be_visible();expect(p.locator('#work')).to_be_hidden();expect(p.locator('.product-sidebar')).to_be_hidden()
            p.reload();expect(p.locator('#login')).to_be_visible();expect(p.locator('#work')).to_be_hidden();expect(p.locator('.product-sidebar')).to_be_hidden()
            check(db+' G01 scoped logout and reload remove protected workspace '+allowed,True)
        finally:p.remove_listener('request',record)
    # Fresh browser with a genuine limited role. No manager cookies.
    roles={r['name']:r['id'] for r in api('iam/list',{})['roles']}
    username='qa-report-reader';password='Disposable browser report reader 054!'
    api('iam/create',{'manager_username':cfg['admin_user'],'manager_password':cfg['admin_password'],'username':username,'password':password,'role':roles['stage-report-reader'],'events':[eid]})
    reader=ctx.browser.new_context(ignore_https_errors=True,viewport=page.viewport_size)
    try:
        p=reader.new_page();p.goto(asset('reports.html'));expect(p.locator('#login')).to_be_visible()
        p.locator('#username').fill(username);p.locator('#password').fill(password);p.locator('#login button').click()
        expect(p.locator('#report')).to_be_visible();expect(p.locator('#finance-note')).to_have_text('مشاهده مبالغ نیازمند مجوز مالی گزارش است.');expect(p.locator('#finance-panel h2')).to_be_hidden();expect(p.locator('#finance')).to_be_hidden();check(db+' restricted report replaces empty finance card with explanatory line',True)
        expect(p.locator('#finance .report-metric')).to_have_count(0);expect(p.locator('#online-payments')).to_be_hidden()
        check(db+' real restricted report reader has no finance or external refund controls',True);report_exports(p,False)
        if evidence is not None:p.screenshot(path=str(evidence/(db+'-eux-report-reader.png')),full_page=True,animations='disabled')
        restricted_navigation(p,'reports.html')
    finally:reader.close()
    # Independent account lifecycle and brand draft usability. All identities are disposable.
    page.goto(asset('users.html'));expect(page.locator('#work')).to_be_visible();expect(page.locator('#rows')).to_contain_text('مدیر نصب سامانه');expect(page.locator('#note')).to_be_hidden()
    page.locator('#add').click();expect(page.locator('#editor')).to_be_visible();expect(page.locator('#role')).to_have_value('')
    page.locator('#new-name').fill(username);page.locator('#new-pass').fill('Synthetic staff password 1405!')
    page.locator('#role').select_option(roles['stage-admission']);page.locator('#scopes input').first.check()
    expect(page.locator('#scope-count')).to_have_text('۱ رویداد انتخاب شده')
    page.locator('#scope-search').fill('رویداد ناموجود آزمایشی');expect(page.locator('#scopes label').first).to_be_hidden();expect(page.locator('#scope-count')).to_have_text('۱ رویداد انتخاب شده');expect(page.locator('#scope-search-result')).to_contain_text('انتخاب‌های خارج از جست‌وجو حفظ می‌شوند');page.locator('#scope-search').fill('');expect(page.locator('#scopes input').first).to_be_checked();check(db+' scope search preserves hidden selected event without expanding authorization',True)
    def manager_confirmation():
        page.locator('#manager-name').fill(cfg['admin_user']);page.locator('#manager-pass').fill(cfg['admin_password'])
    manager_confirmation();page.locator('#submit').click()
    expect(page.locator('#error')).to_contain_text('این نام کاربری قبلاً ثبت شده است.')
    expect(page.locator('#editor')).to_be_visible();expect(page.locator('#new-name')).to_have_value(username);expect(page.locator('#role')).to_have_value(roles['stage-admission']);expect(page.locator('#new-pass')).to_have_value('');expect(page.locator('#manager-pass')).to_have_value('');expect(page.locator('#new-name')).to_be_focused()
    assert page.evaluate("window.SoknaPage.current().state()")=='draft'
    check(db+' duplicate staff creation retains nonsecret draft, clears credentials and focuses correction',True)
    if evidence is not None:page.screenshot(path=str(evidence/(db+'-iam-duplicate.png')),full_page=True,animations='disabled')
    staff='qa-eux-staff';page.locator('#new-name').fill(staff);page.locator('#new-pass').fill('Synthetic staff password 1405!');manager_confirmation()
    iam_writes=[]
    def iam_create_url(value):return urllib.parse.parse_qs(urllib.parse.urlsplit(value).query).get('route')==['iam/create']
    def lose_iam_create(route):
        import http.client,ssl
        target=urllib.parse.urlsplit(route.request.url);assert target.scheme=='https' and (target.hostname=='localhost' or target.hostname.endswith('.qa.invalid'))
        headers={k:v for k,v in route.request.all_headers().items() if k.lower() not in ('host','content-length','connection','accept-encoding')};headers['Host']=target.netloc
        conn=http.client.HTTPSConnection('127.0.0.1',target.port,context=ssl._create_unverified_context(),timeout=20)
        try:
            conn.request('POST',target.path+'?'+target.query,body=route.request.post_data_buffer,headers=headers);response=conn.getresponse();raw=response.read();assert response.status==200;iam_writes.append(json.loads(raw))
        finally:conn.close()
        route.abort('failed')
    page.route(iam_create_url,lose_iam_create);page.locator('#submit').click();expect(page.locator('#iam-pending')).to_be_visible();expect(page.locator('#submit')).to_be_disabled();expect(page.locator('#reconcile')).to_be_focused();expect(page.locator('#new-pass')).to_have_value('');expect(page.locator('#manager-pass')).to_have_value('');expect(page.locator('#iam-pending-reference')).not_to_have_attribute('open','');page.locator('#iam-pending-reference summary').click();key=page.locator('#iam-pending-key').inner_text();assert re.fullmatch('[a-f0-9]{32}',key);page.unroute(iam_create_url)
    if evidence is not None:page.screenshot(path=str(evidence/(db+'-iam-uncertain.png')),full_page=True,animations='disabled')
    def iam_list_url(value):return urllib.parse.parse_qs(urllib.parse.urlsplit(value).query).get('route')==['iam/lifecycle/list']
    post_receipt_requests=[]
    def track_iam_request(req):
        route=urllib.parse.parse_qs(urllib.parse.urlsplit(req.url).query).get('route',[''])[0]
        if req.method=='POST' and route.startswith('iam/'):post_receipt_requests.append(route)
    page.on('request',track_iam_request);page.route(iam_list_url,lambda route:route.abort('failed'))
    page.locator('#reconcile').click();expect(page.locator('#editor')).to_be_hidden();expect(page.locator('#note')).to_contain_text('ثبت قطعی تغییر حساب');expect(page.locator('#refresh')).to_have_text('فقط بازخوانی فهرست کاربران');expect(page.locator('#refresh')).to_be_visible();expect(page.locator('#work')).to_be_hidden();expect(page.locator('#refresh')).to_be_focused()
    if evidence is not None:page.screenshot(path=str(evidence/(db+'-iam-committed-read-outage.png')),full_page=True,animations='disabled')
    page.unroute(iam_list_url);page.locator('#refresh').click();expect(page.locator('#work')).to_be_visible();expect(page.locator('#note')).to_contain_text('ثبت قطعی تغییر حساب');expect(page.locator('#refresh')).to_be_hidden();assert post_receipt_requests==['iam/lifecycle/receipt','iam/lifecycle/list','iam/lifecycle/list'],post_receipt_requests;page.remove_listener('request',track_iam_request)
    # Independent API witness after the UI-only request trace has closed.
    receipt=api('iam/lifecycle/receipt',{'key':key});assert len(iam_writes)==1 and receipt['id']==iam_writes[0]['id'] and receipt['epoch']=='1' and receipt['operation']=='create' and receipt['recorded'] is True
    check(db+' recovered IAM receipt survives directory outage; exact read-only retry without second mutation',True)
    check(db+' actual lost IAM creation response resolves exact receipt without replay or credentials',True)
    entry=page.locator('#rows article').filter(has_text=staff);expect(entry).to_have_count(1)
    check(db+' actual create staff after correction',True)
    # IAM-01: use the actual directory already populated by official IAM operations.
    directory=api('iam/lifecycle/list',{})['users'];count=len(directory);before_ids=sorted(u['id'] for u in directory)
    directory_requests=[]
    def track_directory(req):
        route=urllib.parse.parse_qs(urllib.parse.urlsplit(req.url).query).get('route',[''])[0]
        if req.method=='POST' and route.startswith('iam/'):directory_requests.append(route)
    page.on('request',track_directory)
    expect(page.locator('#count')).to_have_attribute('role','status')
    expect(page.locator('#rows article')).to_have_count(count)
    page.locator('#search').fill(staff.upper());expect(page.locator('#rows article')).to_have_count(1);expect(entry).to_be_visible()
    page.locator('#status').select_option('inactive');expect(page.locator('#rows article')).to_have_count(0);expect(page.locator('#rows')).to_contain_text('مطابق جست‌وجو و وضعیت')
    expect(page.locator('#clear-filters')).to_be_visible()
    if evidence is not None:page.screenshot(path=str(evidence/(db+'-iam-directory-empty-filter.png')),animations='disabled')
    page.locator('#clear-filters').click();expect(page.locator('#search')).to_be_focused();expect(page.locator('#status')).to_have_value('all');expect(page.locator('#rows article')).to_have_count(count);expect(page.locator('#clear-filters')).to_be_hidden()
    manager_entry=page.locator('#rows article').filter(has_text='مدیر نصب سامانه');expect(manager_entry).to_have_count(1);expect(manager_entry.locator('button')).to_have_count(0)
    for width in (390,1440):
        prior_view=page.viewport_size;page.set_viewport_size({'width':width,'height':844 if width==390 else 1000})
        expect(page.locator('#count')).to_be_visible();assert page.evaluate('document.documentElement.scrollWidth<=innerWidth+1')
        if evidence is not None:page.screenshot(path=str(evidence/(db+'-iam-directory-'+str(width)+'.png')),animations='disabled')
        page.set_viewport_size(prior_view)
    assert not directory_requests
    page.remove_listener('request',track_directory)
    assert sorted(u['id'] for u in api('iam/lifecycle/list',{})['users'])==before_ids
    check(db+' IAM-01 actual directory search and status intersection, empty result, clear focus and manager action protection without mutation',True)
    if db=='sz_v3_browser_direct':
        # Provision isolated registration events before the already-required role transition.
        # Do not consume a second reauthentication attempt later in the same fixture.
        from datetime import datetime,timedelta
        from zoneinfo import ZoneInfo
        fresh=[];scoped_price_irr='650000';start=datetime.now(ZoneInfo('Asia/Tehran'))+timedelta(days=3)
        for i in range(3):
            mid=str(uuid.uuid4());title='آزمایش محدوده ثبت‌نام '+str(i+1)
            created=api('manage/save',{'id':mid,'version':0,'title':title,'venue':'سالن نمونه','starts_at':start.strftime('%Y-%m-%dT%H:%M'),'ends_at':(start+timedelta(hours=2)).strftime('%Y-%m-%dT%H:%M'),'capacity':5,'slug':'scoped-reg-'+str(i+1),'summary':'','price_irr':scoped_price_irr})
            assert created['id']==mid and created['version']==1
            for v,act in enumerate(('schedule','open','publish'),1):
                changed=api('manage/action',{'id':mid,'version':v,'action':act});assert changed['version']==v+1
            fresh.append(mid)
        # A concurrent legitimate change must not let an old disable form act on the new epoch.
        u=next(u for u in api('iam/lifecycle/list',{})['users'] if u['username']==staff)
        entry.get_by_role('button',name='غیرفعال‌کردن',exact=True).click()
        api('iam/lifecycle/role',{'manager_username':cfg['admin_user'],'manager_password':cfg['admin_password'],'target':u['id'],'expected':u['epoch'],'role':roles['stage-registration'],'events':[eid,*fresh[:2]]})
        manager_confirmation();page.locator('#submit').click();expect(page.locator('#error')).to_contain_text('نسخه حساب تغییر کرده است');expect(page.locator('#submit')).to_be_disabled();expect(page.locator('#reconcile')).to_be_focused()
        if evidence is not None:page.screenshot(path=str(evidence/(db+'-iam-stale.png')),full_page=True,animations='disabled')
        page.locator('#reconcile').click();expect(page.locator('#editor')).to_be_hidden();expect(entry).to_contain_text('ثبت‌نام و صدور بلیت');expect(entry).to_contain_text('فعال')
        check(db+' actual stale disable rejected and reconciled, newer role preserved',True)
    else:
        entry.get_by_role('button',name='غیرفعال‌کردن',exact=True).click();manager_confirmation();page.locator('#submit').click();expect(page.locator('#editor')).to_be_hidden();expect(entry).to_contain_text('غیرفعال')
        page.locator('#status').select_option('inactive');expect(entry).to_be_visible();expect(entry.locator('button')).to_have_count(1)
        expect(entry.get_by_role('button',name='فعال‌سازی مجدد',exact=True)).to_be_visible()
        page.locator('#status').select_option('active');expect(entry).to_have_count(0)
        page.locator('#status').select_option('inactive');entry.get_by_role('button',name='فعال‌سازی مجدد',exact=True).click();page.locator('#new-pass').fill('Synthetic changed staff password 1405!');manager_confirmation();page.locator('#submit').click();expect(page.locator('#editor')).to_be_hidden();expect(page.locator('#status')).to_have_value('inactive');expect(entry).to_have_count(0)
        page.locator('#clear-filters').click();expect(entry.get_by_role('button',name='غیرفعال‌کردن',exact=True)).to_be_visible()
        check(db+' IAM-01 actual disabled and reenabled account moves between filters while filter survives directory reload',True)
        check(db+' actual staff disable and reenable with expected epoch',True)
    scoped=ctx.browser.new_context(ignore_https_errors=True,viewport=page.viewport_size)
    try:
        allowed='registration.html' if db=='sz_v3_browser_direct' else 'staff.html'
        p=scoped.new_page();p.goto(asset(allowed));expect(p.locator('#login')).to_be_visible()
        p.locator('#username').fill(staff);p.locator('#password').fill('Synthetic staff password 1405!' if db=='sz_v3_browser_direct' else 'Synthetic changed staff password 1405!');p.locator('#login button').click()
        expect(p.locator('#work')).to_be_visible()
        def select_scoped():
            # A scoped role starts without a remembered manager event; select its actual allowed option.
            expect(p.locator('#event option[value="'+eid+'"]')).to_have_count(1)
            p.locator('#event').select_option(eid);expect(p.locator('#event')).to_have_value(eid)
        select_scoped()
        # Operational evidence for the existing limited identities, not another navigation-only test.
        # All mutations are ordinary synthetic reservations in this already-disposable event.
        scoped_qty=1 if allowed=='registration.html' else 2
        scoped_hold=api('hold',{'event':eid,'type':cat['types'][0]['id'],'first':'شاهد نقش محدود','last':'عملیات آزمایشی','phone':None,'source':'in_person','quantity':scoped_qty,'key':uuid.uuid4().hex})
        scoped_res=scoped_hold['reservation_id'];assert scoped_hold['quantity']==scoped_qty
        scoped_body={'event':eid,'reservation':scoped_res,'amount_irr':scoped_hold['amount_irr'],'method':'cash','reference':None,'key':uuid.uuid4().hex}
        def scoped_api(name,body=None,status=200):
            result=p.evaluate("""async ({name,body})=>{const s=await fetch('api/session').then(r=>r.json());const r=await fetch('api/'+name,body===null?{}:{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrf},body:JSON.stringify(body)});return [r.status,await r.json()]}""",{'name':name,'body':body})
            assert result[0]==status,(name,result[0],status)
            return result[1]
        def scope_shot(name,selector):
            prior=p.viewport_size
            for width in (390,1440):
                p.set_viewport_size({'width':width,'height':900});p.locator(selector).scroll_into_view_if_needed()
                assert p.evaluate('document.documentElement.scrollWidth<=innerWidth+1')
                if evidence is not None:p.screenshot(path=str(evidence/(db+'-'+name+'-'+str(width)+'.png')),animations='disabled')
            p.set_viewport_size(prior)
        caps=scoped_api('session');assert caps['authenticated'] and not caps['nav_reports'] and not caps.get('ticket_management',False)
        if allowed=='registration.html':
            # Real confirmation and ticket output by registration staff, not manager.
            assert caps['nav_registration'] and not caps['nav_admission']
            before=api('report/summary',{'event':eid})
            p.reload();expect(p.locator('#work')).to_be_visible();select_scoped()
            row=p.locator('#rows .reservation-row').filter(has_text='شاهد نقش محدود عملیات آزمایشی')
            expect(row).to_have_count(1);row.locator('.confirm-open').click()
            expect(p.locator('#confirm')).to_be_visible();expect(p.locator('#submit-confirm')).to_be_disabled()
            expect(p.locator('#received')).to_have_value('');p.locator('#received-full').click()
            p.locator('#method').select_option('cash');expect(p.locator('#ack')).not_to_be_checked()
            p.locator('#ack').check();expect(p.locator('#submit-confirm')).to_be_enabled()
            confirm_count=[]
            def trace_scoped_confirm(req):
                u=urllib.parse.urlsplit(req.url)
                if req.method=='POST' and (u.path.endswith('/api/confirm') or urllib.parse.parse_qs(u.query).get('route')==['confirm']):
                    d=req.post_data_json;confirm_count.append((d['event'],d['reservation'],d['amount_irr']))
            p.on('request',trace_scoped_confirm)
            try:
                scope_shot('scoped-registration-confirm','#confirm')
                p.locator('#submit-confirm').click();expect(p.locator('#recent-reservation-action')).to_have_text('نمایش بلیت همین رزرو')
                assert confirm_count==[(eid,scoped_res,scoped_hold['amount_irr'])]
                p.locator('#recent-reservation-action').click();expect(p.locator('#ticket-card')).to_be_visible()
                expect(p.locator('#ticket-full[data-ready="true"]')).to_be_visible(timeout=15000)
                with p.expect_download() as downloaded:p.locator('#ticket-full').click()
                raw=Path(downloaded.value.path()).read_bytes()
                # Staff output is deliberately PNG; owner/customer output is JPEG.
                assert downloaded.value.suggested_filename=='sokna-ticket.png'
                assert raw[:8]==bytes.fromhex('89504e470d0a1a0a') and raw[12:16]==b'IHDR' and raw[-12:]==bytes.fromhex('0000000049454e44ae426082')
                assert int.from_bytes(raw[16:20],'big')>1 and int.from_bytes(raw[20:24],'big')>1
                scope_shot('scoped-registration-ticket','#ticket-card h2')
                expect(p.locator('#ticket-link-actions')).to_be_visible(timeout=15000)
                p.locator('#ticket-template-options summary').click()
                expect(p.locator('#ticket-template-save')).to_be_hidden()
                preview=p.locator('#ticket-message-preview').inner_text()
                link=preview.split('بلیت اختصاصی: ',1)[1].splitlines()[0]
                parts=urllib.parse.urlsplit(link)
                event,res,proof=parts.fragment.removeprefix('pass=').split('.')
                material=api('ticket/retrieve',{'event':eid,'reservation':scoped_res})
                assert event==eid and res==scoped_res and len(proof)==64 and proof!=material['token'] and material['token'] not in preview
                original=p.locator('#ticket-template').input_value()
                p.locator('#ticket-template').fill('{{unknown}} {{ticket_url}}')
                expect(p.locator('#ticket-template-error')).to_be_visible()
                p.locator('#ticket-template-reset').click()
                expect(p.locator('#ticket-template')).to_have_value(original)
                expect(p.locator('#ticket-template-error')).to_be_hidden()
                # Intercept the external browser action only, never contact WhatsApp in CI.
                p.evaluate("()=>{window.__wa=[];window.__cf=[];const native=window.confirm;window.confirm=(...args)=>{const v=native(...args);window.__cf.push(v);return v;};window.open=(...args)=>{window.__wa.push(args);return null;};}")
                assert p.evaluate('window.__wa.length')==0, 'stub must not execute while installed'
                dialogs=[]
                expected_dialog='متن و لینک محرمانه این بلیت به واتساپ منتقل شود؟ گیرنده را خودتان انتخاب و ارسال را بررسی کنید.'
                def decide_whatsapp(dialog,accept):
                    dialogs.append({'type':dialog.type,'message':dialog.message,'accepted':accept})
                    if accept and dialog.type=='confirm' and dialog.message==expected_dialog:dialog.accept()
                    else:dialog.dismiss()
                p.once('dialog',lambda d:decide_whatsapp(d,False));p.locator('#ticket-whatsapp').click()
                assert dialogs==[{'type':'confirm','message':expected_dialog,'accepted':False}],dialogs
                assert p.evaluate('window.__cf')==[False] and p.evaluate('window.__wa.length')==0
                p.once('dialog',lambda d:decide_whatsapp(d,True));p.locator('#ticket-whatsapp').click()
                assert len(dialogs)==2 and dialogs[1]=={'type':'confirm','message':expected_dialog,'accepted':True},dialogs
                assert p.evaluate('window.__cf')==[False,True]
                wa=p.evaluate('window.__wa');assert len(wa)==1 and wa[0][1:]==['_blank','noopener,noreferrer']
                print('WA_DIALOG_WITNESS '+json.dumps({'dialogs':dialogs,'cancel_open_count':0,'accept_open_count':len(wa)},ensure_ascii=False),flush=True)
                wu=urllib.parse.urlsplit(wa[0][0]);assert wu.scheme=='https' and wu.netloc=='wa.me' and urllib.parse.parse_qs(wu.query)['text']==[preview]
                share=scoped_api('ticket/link',{'event':eid,'reservation':scoped_res});assert share['manual']==[] and share['template_editable'] is False
                scoped_api('ticket/template-save',{'revision':share['template_revision'],'template':'{{ticket_url}}'},403)
                p.locator('#ticket-manual-options summary').click();p.locator('#ticket-manual-channel').select_option('whatsapp');p.once('dialog',lambda d:d.dismiss());p.locator('#ticket-manual-save').click();assert scoped_api('ticket/link',{'event':eid,'reservation':scoped_res})['manual']==[]
                p.once('dialog',lambda d:d.accept());p.locator('#ticket-manual-save').click();expect(p.locator('#ticket-manual-list')).to_contain_text('واتساپ');expect(p.locator('#ticket-manual-status')).to_contain_text('تحویل توسط سرویس تأیید نشده است')
                assert len(scoped_api('ticket/link',{'event':eid,'reservation':scoped_res})['manual'])==1
                guest=ctx.browser.new_context(ignore_https_errors=True,viewport={'width':390,'height':900})
                try:
                    g=guest.new_page();g.goto(link)
                    expect(g.locator('#ticket-card')).to_be_visible(timeout=15000)
                    assert g.evaluate('location.hash')==''
                    expect(g.locator('#ticket-full[data-ready="true"]')).to_be_visible(timeout=15000)
                    assert g.evaluate('document.documentElement.scrollWidth<=innerWidth+1')
                    def linked(data,csrf=True):
                        return g.evaluate("""async ({data,csrf})=>{const s=await fetch('api/session').then(r=>r.json());const headers={'Content-Type':'application/json'};if(csrf)headers['X-CSRF-Token']=s.csrf;const r=await fetch('api/public/ticket-link',{method:'POST',headers,body:JSON.stringify(data)});return [r.status,await r.json(),s.authenticated,r.headers.get('Cache-Control')]}""",{'data':data,'csrf':csrf})
                    request={'event':eid,'reservation':scoped_res,'proof':proof}
                    valid=linked(request);assert valid[0]==200 and valid[1]==material and valid[2] is False and 'no-store' in valid[3]
                    wrong=('0' if proof[0]!='0' else '1')+proof[1:]
                    for invalid in [dict(request,proof=wrong),dict(request,proof=material['token']),dict(request,event=str(uuid.uuid4())),dict(request,reservation=str(uuid.uuid4()))]:
                        assert linked(invalid)[0]==404
                    assert linked(request,False)[0]==403
                    check(db+' TKT secure independent link renders real ticket anonymously; invalid proof, QR, foreign event and no CSRF denied; manual WhatsApp confirmed locally only',True)
                finally:guest.close()

                expect(row.locator('.reissue-open')).to_have_count(0)
                expect(p.locator('#ticket-management')).to_be_hidden()
            finally:p.remove_listener('request',trace_scoped_confirm)
            p.locator('#ticket-close').click();expect(p.locator('#ticket-card')).to_be_hidden()
            after=api('report/summary',{'event':eid})
            assert after['confirmed_people']==before['confirmed_people']+1 and after['held_people']==before['held_people']-1
            assert int(after['finance']['receipts_irr'])-int(before['finance']['receipts_irr'])==int(scoped_hold['amount_irr'])
            assert int(after['finance']['net_irr'])-int(before['finance']['net_irr'])==int(scoped_hold['amount_irr'])
            scoped_rows=api('registration/page',{'event':eid,'after':None,'limit':20,'query':'شاهد نقش محدود عملیات آزمایشی'})['rows']
            assert len(scoped_rows)==1 and scoped_rows[0]['id']==scoped_res and scoped_rows[0]['status']=='confirmed'
            assert scoped_rows[0]['amount_irr']==scoped_hold['amount_irr'] and scoped_rows[0]['quantity']==1
            scoped_api('report/summary',{'event':eid},403)
            if api('session').get('ticket_management',False):scoped_api('ticket/manage',{'event':eid,'reservation':scoped_res},403)
            check(db+' REG-04/07 restricted registration confirms exact real amount and downloads authorized PNG without finance-report or reissue permission',True)
        else:
            assert caps['nav_admission'] and not caps['nav_registration']
            receipt=api('confirm',scoped_body);assert receipt['reservation_id']==scoped_res and receipt['quantity']==2
            scoped_ticket=api('ticket/retrieve',{'event':eid,'reservation':scoped_res})
            # A real cancelled ticket and a real consumed ticket expose no admission action.
            before=api('report/summary',{'event':eid})
            scoped_admits=[]
            def trace_scoped_admit(req):
                u=urllib.parse.urlsplit(req.url)
                if req.method=='POST' and (u.path.endswith('/api/qr/admit') or urllib.parse.parse_qs(u.query).get('route')==['qr/admit']):scoped_admits.append(req.post_data_json['quantity'])
            p.on('request',trace_scoped_admit)
            try:
                manual_source(p);p.locator('#token').fill(token);p.locator('#scan button[type=submit]').click()
                expect(p.locator('#ticket-status')).to_have_text('نامعتبر');expect(p.locator('#ticket-counts')).to_be_hidden();expect(p.locator('#admit')).to_be_hidden()
                assert not scoped_admits
                manual_source(p);p.locator('#token').fill(group_token);p.locator('#scan button[type=submit]').click()
                expect(p.locator('#ticket-status')).to_have_text('استفاده شده');expect(p.locator('#admit')).to_be_hidden();assert not scoped_admits
                manual_source(p);p.locator('#token').fill(scoped_ticket['token']);p.locator('#scan button[type=submit]').click()
                expect(p.locator('#ticket-status')).to_have_text('معتبر');expect(p.locator('#remaining-limit')).to_have_text('۲')
                p.locator('#qty').fill('۱');p.locator('#admit button[type=submit]').click()
                expect(p.locator('#ticket-status')).to_have_text('ورود ثبت شد');expect(p.locator('#remaining')).to_have_text('۱');expect(p.locator('#result-heading')).to_be_focused()
                assert scoped_admits==[1]
                scope_shot('scoped-admission-partial','#result-heading')
                p.locator('#recheck-ticket').click();expect(p.locator('#ticket-status')).to_have_text('پذیرش جزئی');expect(p.locator('#remaining-limit')).to_have_text('۱')
                assert scoped_admits==[1]
                actual=scoped_api('qr/preview',{'event':eid,'token':scoped_ticket['token']})
                assert actual['status']=='partial' and actual['admitted']==1 and actual['remaining']==1 and len(actual['recent_admissions'])==1 and actual['recent_admissions'][0]['by_current_account'] is True
                after=api('report/summary',{'event':eid})
                assert after['admitted_people']==before['admitted_people']+1 and after['remaining_people']==before['remaining_people']-1
                assert after['finance']==before['finance']
                scoped_api('ticket/retrieve',{'event':eid,'reservation':scoped_res},403);scoped_api('report/summary',{'event':eid},403)
                check(db+' ADM-01/02 scoped admission rejects cancelled and used QR and commits one exact person; same-ticket read and ledger role isolation',True)
            finally:p.remove_listener('request',trace_scoped_admit)
        restricted_navigation(p,allowed)
    finally:scoped.close()
    page.goto(asset('brand.html'));expect(page.locator('#brand-form')).to_be_visible();original=page.locator('#brand-name').input_value()
    page.locator('#brand-name').fill('پیش‌نویس آزمایشی');page.once('dialog',lambda d:d.dismiss());page.locator('#brand-reload').click();expect(page.locator('#brand-name')).to_have_value('پیش‌نویس آزمایشی')
    page.once('dialog',lambda d:d.accept());page.locator('#brand-reload').click();expect(page.locator('#brand-name')).to_have_value(original)
    check(db+' brand reload asks before discarding unsaved changes',True)
    page.locator('#brand-logo-action').select_option('replace')
    page.locator('#brand-logo').set_input_files({'name':'fake.png','mimeType':'image/png','buffer':b'not an image'})
    expect(page.locator('#brand-note')).to_contain_text('تصویر قابل نمایش نیست.');expect(page.locator('#brand-logo')).to_have_value('')
    check(db+' invalid brand image resets the local preview without mutation',True)
    if evidence is not None:page.screenshot(path=str(evidence/(db+'-brand-invalid.png')),full_page=True,animations='disabled')
    expect(page.locator('#brand-save')).to_be_disabled();page.locator('#brand-logo-action').select_option('keep');expect(page.locator('#brand-save')).to_be_disabled()
    saved=api('brand/read',{});brand_writes=[];brand_requests=[]
    def brand_url(value):
        u=urllib.parse.urlsplit(value);return u.path.endswith('/api/brand/save') or urllib.parse.parse_qs(u.query).get('route')==['brand/save']
    def brand_trace(req):
        if req.method=='POST' and brand_url(req.url):brand_requests.append(req.post_data_json['revision'])
    page.on('request',brand_trace)
    page.locator('#brand-name').fill('   ');page.locator('#brand-save').click()
    expect(page.locator('#brand-name')).to_be_focused();assert not page.locator('#brand-name').evaluate('(e)=>e.validity.valid');assert not brand_requests and api('brand/read',{})==saved
    page.locator('#brand-name').fill(original+' آزمایش');page.locator('#brand-phone').fill('abc');page.locator('#brand-save').click()
    expect(page.locator('#brand-phone')).to_be_focused();assert not page.locator('#brand-phone').evaluate('(e)=>e.validity.valid');assert not brand_requests and api('brand/read',{})==saved
    page.locator('#brand-phone').fill(saved['phone']);page.locator('#brand-email').fill('qa@localhost')
    assert page.locator('#brand-email').evaluate('(e)=>e.validity.valid')
    with page.expect_response(lambda resp:brand_url(resp.url) and resp.request.method=='POST') as invalid:
        page.locator('#brand-save').click()
    assert invalid.value.status==400
    expect(page.locator('#brand-form-result')).to_have_text('اطلاعات یا تصویر معتبر نیست.');expect(page.locator('#brand-form-result')).to_be_focused()
    expect(page.locator('#brand-name')).to_have_value(original+' آزمایش');expect(page.locator('#brand-email')).to_have_value('qa@localhost');expect(page.locator('#brand-save')).to_be_enabled();assert api('brand/read',{})==saved and brand_requests==[saved['revision']]
    shot('brand-contextual-invalid');check(db+' brand client validation and authoritative rejection preserve draft without revision',True)
    page.locator('#brand-email').fill(saved['email']);expect(page.locator('#brand-save')).to_be_enabled()
    def lose_brand(route):
        import http.client,ssl
        target=urllib.parse.urlsplit(route.request.url);assert target.scheme=='https' and (target.hostname=='localhost' or target.hostname.endswith('.qa.invalid'))
        headers={k:v for k,v in route.request.all_headers().items() if k.lower() not in ('host','content-length','connection','accept-encoding')};headers['Host']=target.netloc
        conn=http.client.HTTPSConnection('127.0.0.1',target.port,context=ssl._create_unverified_context(),timeout=20)
        try:
            conn.request('POST',target.path+'?'+target.query,body=route.request.post_data_buffer,headers=headers);response=conn.getresponse();raw=response.read();assert response.status==200;brand_writes.append(json.loads(raw))
        finally:conn.close()
        route.abort('failed')
    page.route(brand_url,lose_brand);page.locator('#brand-save').click();expect(page.locator('#brand-note')).to_contain_text('نتیجه ذخیره قطعی نیست');expect(page.locator('#brand-save')).to_be_disabled();expect(page.locator('#brand-reload')).to_be_focused();expect(page.locator('#brand-name')).to_have_value(original+' آزمایش');shot('brand-unknown');page.unroute(brand_url)
    page.locator('#brand-reload').click();expect(page.locator('#brand-note')).to_contain_text('رسید قطعی درخواست قبلی نیست');expect(page.locator('#brand-name')).to_have_value(original+' آزمایش');expect(page.locator('#brand-save')).to_be_disabled();actual=api('brand/read',{});assert len(brand_writes)==1 and actual==brand_writes[0] and actual['revision']==saved['revision']+1 and brand_requests==[saved['revision'],saved['revision']];expect(page.locator('#brand-note')).to_be_focused()
    check(db+' lost actual brand save response is not inferred as receipt from read; no duplicate revision',True);shot('brand-reconciled')
    page.locator('#brand-name').fill(original);page.locator('#brand-save').click();expect(page.locator('#brand-form-result')).to_have_text('تنظیمات هویت ذخیره شد.');expect(page.locator('#brand-form-result')).to_be_focused();expect(page.locator('#brand-note')).to_be_hidden();expect(page.locator('#brand-save')).to_be_disabled();assert api('brand/read',{})==dict(saved,revision=saved['revision']+2) and brand_requests==[saved['revision'],saved['revision'],actual['revision']];shot('brand-contextual-success')
    # BRD-01: actual valid logo, palette and public contact lifecycle, without changing unrelated data.
    import base64
    initial_brand=api('brand/read',{});assert initial_brand['logo_id'] is None
    guestctx=ctx.browser.new_context(ignore_https_errors=True,viewport={'width':390,'height':844})
    try:
        guest=guestctx.new_page();guest.goto(asset('events-public.html'))
        expect(guest.locator('.topbar .context b')).to_have_text(initial_brand['display_name'])
        phone='+989000000001';email='qa-contact@example.invalid'
        page.locator('#brand-palette').select_option('navy' if initial_brand['palette']!='navy' else 'plum')
        palette=page.locator('#brand-palette').input_value()
        page.locator('#brand-phone').fill(phone);page.locator('#brand-email').fill(email)
        page.locator('#brand-logo-action').select_option('replace')
        valid_logo=page.evaluate("""()=>{const c=document.createElement('canvas');c.width=192;c.height=128;const x=c.getContext('2d');x.fillStyle='#267b75';x.fillRect(0,0,192,128);x.fillStyle='#ffffff';x.fillRect(32,32,128,64);return c.toDataURL('image/png').split(',')[1]}""")
        page.locator('#brand-logo').set_input_files({'name':'synthetic-brand.png','mimeType':'image/png','buffer':base64.b64decode(valid_logo)})
        page.wait_for_function("document.getElementById('brand-preview').src.startsWith('blob:')&&document.getElementById('brand-preview').complete&&document.getElementById('brand-preview').naturalWidth===192")
        assert api('public/brand')==initial_brand
        expect(page.locator('#brand-save')).to_be_enabled();page.locator('#brand-save').click()
        expect(page.locator('#brand-form-result')).to_have_text('تنظیمات هویت ذخیره شد.');expect(page.locator('#brand-form-result')).to_be_focused();expect(page.locator('#brand-note')).to_be_hidden();expect(page.locator('#brand-save')).to_be_disabled()
        changed_brand=api('brand/read',{})
        assert changed_brand['revision']==initial_brand['revision']+1 and changed_brand['logo_id'] and changed_brand['palette']==palette and changed_brand['phone']==phone and changed_brand['email']==email
        assert api('public/brand')==changed_brand
        guest.reload();expect(guest.locator('html')).to_have_attribute('data-brand-palette',palette)
        expect(guest.locator('#brand-contacts')).to_contain_text(phone);expect(guest.locator('#brand-contacts')).to_contain_text(email)
        contacts=guest.locator('#brand-contacts bdi')
        expect(contacts).to_have_count(2)
        expect(contacts.nth(0)).to_have_text(phone)
        expect(contacts.nth(1)).to_have_text(email)
        for contact in [contacts.nth(0),contacts.nth(1)]:
            expect(contact).to_have_attribute('dir','ltr')
            expect(contact).to_have_css('direction','ltr')
            expect(contact).to_have_css('unicode-bidi','isolate')
        guest.wait_for_function("""id=>{const img=document.querySelector('.topbar .context img');return img.complete&&img.naturalWidth>0&&img.src.includes(id)}""",arg=changed_brand['logo_id'])
        # Public derivative is an actual JPEG, served by the installed route, not the local preview.
        image_result=guest.evaluate("""async()=>{const r=await fetch(document.querySelector('.topbar .context img').src);const b=new Uint8Array(await r.arrayBuffer());return {status:r.status,mime:r.headers.get('content-type'),jpeg:b[0]===255&&b[1]===216}}""")
        assert image_result['status']==200 and image_result['mime'].startswith('image/jpeg') and image_result['jpeg']
        for width in (390,1440):
            guest.set_viewport_size({'width':width,'height':844 if width==390 else 1000})
            guest.locator('#brand-contacts').scroll_into_view_if_needed()
            assert guest.evaluate('document.documentElement.scrollWidth<=innerWidth+1')
            if evidence is not None:guest.screenshot(path=str(evidence/(db+'-brand-public-'+str(width)+'.png')),animations='disabled')
        check(db+' BRD-01 valid logo and contacts published atomically from exact installed brand revision',True)
        page.locator('#brand-palette').select_option(initial_brand['palette'])
        page.locator('#brand-phone').fill(initial_brand['phone']);page.locator('#brand-email').fill(initial_brand['email'])
        page.locator('#brand-logo-action').select_option('remove');page.locator('#brand-save').click()
        expect(page.locator('#brand-form-result')).to_have_text('تنظیمات هویت ذخیره شد.');expect(page.locator('#brand-form-result')).to_be_focused();expect(page.locator('#brand-note')).to_be_hidden()
        restored_brand=api('brand/read',{})
        assert restored_brand==dict(initial_brand,revision=changed_brand['revision']+1) and api('public/brand')==restored_brand
        guest.reload();expect(guest.locator('html')).to_have_attribute('data-brand-palette',initial_brand['palette'])
        if not initial_brand['phone'] and not initial_brand['email']:expect(guest.locator('#brand-contacts')).to_be_hidden()
        guest.wait_for_function("document.querySelector('.topbar .context img').complete&&document.querySelector('.topbar .context img').src.includes('brand-icon.png')")
        assert brand_requests==[saved['revision'],saved['revision'],actual['revision'],initial_brand['revision'],changed_brand['revision']]
        check(db+' BRD-01 explicit removal restores default mark and prior public settings in fresh view',True)
    finally:guestctx.close();page.remove_listener('request',brand_trace)
    # ADM-02: separate real group in the same disposable admission window after earlier exact-count checks.
    delta_hold=api('hold',{'event':eid,'type':cat['types'][0]['id'],'first':'گروه آزمایشی','last':'رسید ناسازگار','phone':None,'source':'in_person','quantity':3,'key':uuid.uuid4().hex})
    delta_res=delta_hold['reservation_id'];assert delta_hold['quantity']==3
    confirmed=api('confirm',{'event':eid,'reservation':delta_res,'amount_irr':delta_hold['amount_irr'],'method':'cash','reference':None,'key':uuid.uuid4().hex});assert confirmed['status']=='confirmed'
    delta_token=api('ticket/retrieve',{'event':eid,'reservation':delta_res})['token']
    page.goto(urllib.parse.urljoin(url,shortcuts['staff']));expect(page.locator('#event')).to_have_value(eid);manual_source(page)
    # ADM-01/02: use this real confirmed group before its first admission; only the HTTP status is inconsistent.
    def preview_delta_url(value):
        u=urllib.parse.urlsplit(value);return u.path.endswith('/api/qr/preview') or urllib.parse.parse_qs(u.query).get('route')==['qr/preview']
    preview_delta_reads=[];preview_delta_writes=[]
    preview_relay=ctx.new_page();preview_relay.goto(asset('events-public.html'))
    def preview_delta_trace(req):
        u=urllib.parse.urlsplit(req.url)
        if req.method=='POST' and (u.path.endswith('/api/qr/admit') or urllib.parse.parse_qs(u.query).get('route')==['qr/admit']):preview_delta_writes.append(True)
    def wrong_preview_status(route):
        preview_delta_reads.append(route.request.post_data_json)
        d=relay_read(preview_relay,route.request)
        assert d['status']=='valid' and d['admitted']==0 and d['remaining']==3
        route.fulfill(status=200,content_type='application/json',body=json.dumps(dict(d,status='used') if len(preview_delta_reads)==1 else d))
    page.on('request',preview_delta_trace);page.route(preview_delta_url,wrong_preview_status)
    try:
        page.locator('#token').fill(delta_token);page.locator('#scan button[type=submit]').click()
        expect(page.locator('#preview-retry')).to_be_focused();expect(page.locator('#result')).to_be_hidden();expect(page.locator('#admit')).to_be_hidden()
        expect(page.locator('#scan-note')).to_contain_text('هیچ ورودی ثبت نشده است')
        view=page.viewport_size
        for width in (390,1440):
            page.set_viewport_size({'width':width,'height':900});expect(page.locator('#preview-retry')).to_be_focused();page.locator('#preview-retry').scroll_into_view_if_needed()
            assert page.evaluate('document.documentElement.scrollWidth<=innerWidth+1')
            if evidence is not None:page.screenshot(path=str(evidence/(db+'-adm-preview-inconsistent-'+str(width)+'.png')),animations='disabled')
        page.set_viewport_size(view)
        page.locator('#preview-retry').click();expect(page.locator('#ticket-status')).to_have_text('معتبر');expect(page.locator('#remaining-limit')).to_have_text('۳')
        expect(page.locator('#result-heading')).to_be_focused();assert len(preview_delta_reads)==2 and preview_delta_reads[0]==preview_delta_reads[1] and not preview_delta_writes
        check(db+' ADM-01/02 inconsistent real preview status rejects result and exact read retry does not admit',True)
    finally:
        page.unroute(preview_delta_url,wrong_preview_status);page.remove_listener('request',preview_delta_trace);preview_relay.close()
    delta_relay=ctx.new_page();delta_relay.goto(asset('events-public.html'));delta_calls=[];outcome_calls=[]
    def delta_url(value):
        u=urllib.parse.urlsplit(value);return u.path.endswith('/api/qr/admit') or urllib.parse.parse_qs(u.query).get('route')==['qr/admit']
    def outcome_trace(req):
        u=urllib.parse.urlsplit(req.url)
        if req.method=='POST' and (u.path.endswith('/api/qr/outcome') or urllib.parse.parse_qs(u.query).get('route')==['qr/outcome']):outcome_calls.append(req.post_data_json)
    def wrong_delta(route):
        assert not delta_calls and route.request.method=='POST'
        request=route.request;body=request.post_data_json
        assert body['event']==eid and body['quantity']==1 and body['expected_admitted']==0
        headers={k:v for k,v in request.all_headers().items() if k.lower() in ('content-type','x-csrf-token','x-sokna-ui-release')}
        result=delta_relay.evaluate("""async ({url,headers,body})=>{if(new URL(url).origin!==location.origin)throw Error('wrong origin');const r=await fetch(url,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',headers,body});return {status:r.status,body:await r.json()};}""",{'url':request.url,'headers':headers,'body':request.post_data})
        assert result['status']==200 and result['body']=={'reservation_id':delta_res,'admitted':1,'remaining':2}
        delta_calls.append({'event':body['event'],'key':body['key']})
        route.fulfill(status=200,content_type='application/json',body=json.dumps(dict(result['body'],admitted=2,remaining=1)))
    page.on('request',outcome_trace);page.route(delta_url,wrong_delta)
    try:
        page.locator('#qty').fill('۱');page.locator('#admit button[type=submit]').click()
        expect(page.locator('#admission-pending')).to_be_visible();expect(page.locator('#reconcile')).to_be_focused();expect(page.locator('#admit')).to_be_hidden();expect(page.locator('#result')).to_be_hidden()
        assert len(delta_calls)==1 and not outcome_calls
        assert page.evaluate("(q)=>{const k=location.pathname.replace(/[^/]+$/, '')+'events-staff-unresolved';return sessionStorage.getItem(k)===JSON.stringify(q);}",delta_calls[0])
        view=page.viewport_size
        for width in (390,1440):
            page.set_viewport_size({'width':width,'height':900});expect(page.locator('#reconcile')).to_be_focused();page.locator('#reconcile').scroll_into_view_if_needed()
            assert page.evaluate('document.documentElement.scrollWidth<=innerWidth+1')
            if evidence is not None:page.screenshot(path=str(evidence/(db+'-adm02-delta-pending-'+str(width)+'.png')),animations='disabled')
        page.set_viewport_size(view)
        page.unroute(delta_url,wrong_delta);page.locator('#reconcile').click();expect(page.locator('#admission-pending')).to_be_hidden();expect(page.locator('#camera')).to_be_focused()
        assert outcome_calls==delta_calls
        actual=api('qr/preview',{'event':eid,'token':delta_token});assert actual['status']=='partial' and actual['admitted']==1 and actual['remaining']==2 and len(actual['recent_admissions'])==1
        manual_source(page);page.locator('#token').fill(delta_token);page.locator('#scan button[type=submit]').click();expect(page.locator('#ticket-status')).to_have_text('پذیرش جزئی');expect(page.locator('#remaining-limit')).to_have_text('۲')
        view=page.viewport_size
        for width in (390,1440):
            page.set_viewport_size({'width':width,'height':900});expect(page.locator('#result-heading')).to_be_focused();page.locator('#result-heading').scroll_into_view_if_needed()
            assert page.evaluate('document.documentElement.scrollWidth<=innerWidth+1')
            if evidence is not None:page.screenshot(path=str(evidence/(db+'-adm02-delta-recovered-'+str(width)+'.png')),animations='disabled')
        page.set_viewport_size(view)
        check(db+' ADM-02 actual one-person commit with wrong HTTP delta preserves exact pending receipt and reconciles without repeated admission',len(delta_calls)==1 and len(outcome_calls)==1)
    finally:
        page.unroute(delta_url,wrong_delta);page.remove_listener('request',outcome_trace);delta_relay.close()
    # Bounded ordinary reservation fixture, independent from the recovery-inventory fixture.
    # Use the same normal manager create/hold path; do not confirm payment or send SMS.
    if db=='sz_v3_browser_direct':
        page.goto(asset('events.html',manage='1'));expect(page.locator('#new')).to_be_visible();page.locator('#new').click();page.locator('#title').fill('آزمایش صفحه بندی رزرو');page.locator('#venue').fill('سالن نمونه');page.locator('#capacity').fill('100');page.locator('#price').fill('650000')
        page.locator('#start-date summary').click();page.locator('#start-date').get_by_role('button',name='ماه بعد').click();page.locator('#start-date .jalali-grid button').first.click();page.locator('#start-time-hour').select_option('17');page.locator('#end-time-hour').select_option('19');page.once('dialog',lambda dialog:dialog.accept());page.locator('#save-publish').click();expect(page.locator('#cards')).to_contain_text('آزمایش صفحه بندی رزرو')
        pid=next(x['id'] for x in api('manage/list',{})['events'] if x['title']=='آزمایش صفحه بندی رزرو');pt=api('registration/catalog',{'event':pid})['types'][0]['id'];ids=[]
        for i in range(21):
            h=api('hold',{'event':pid,'type':pt,'first':'صفحه بندی','last':f'نمونه {i:02d}','phone':None,'source':'in_person','quantity':1,'key':uuid.uuid4().hex});ids.append(h['reservation_id'])
        assert len(set(ids))==21
        page.goto(asset('registration.html')+'#event='+pid);expect(page.locator('#event')).to_have_value(pid);expect(page.locator('#rows .reservation-row')).to_have_count(20);first=page.locator('#rows .reservation-head b').all_text_contents();expect(page.locator('#previous-page')).to_be_disabled();expect(page.locator('#next')).to_be_enabled()
        page.locator('#jump-sale').click();page.locator('#first').fill('پیش‌نویس محفوظ');expect(page.locator('#sale-panel')).to_have_attribute('open','');page.locator('#next').click();expect(page.locator('#rows .reservation-row')).to_have_count(1);expect(page.locator('#search-result')).to_contain_text('صفحه ۲');last=page.locator('#rows .reservation-head b').all_text_contents();assert len(set(first+last))==21;expect(page.locator('#next')).to_be_disabled();expect(page.locator('#previous-page')).to_be_enabled();expect(page.locator('#sale-panel')).not_to_have_attribute('open','');expect(page.locator('#search-result')).to_be_focused();expect(page.locator('#first')).to_have_value('پیش‌نویس محفوظ');shot('registration-pagination')
        page.locator('#jump-sale').click();expect(page.locator('#first')).to_have_value('پیش‌نویس محفوظ');page.locator('#first').fill('');page.locator('#jump-search').click()
        page.locator('#previous-page').click();expect(page.locator('#rows .reservation-row')).to_have_count(20);assert page.locator('#rows .reservation-head b').all_text_contents()==first;expect(page.locator('#search-result')).to_contain_text('صفحه ۱')
        page.locator('#search-query').fill('نمونه 20');page.locator('#reservation-search button[type=submit]').click();expect(page.locator('#rows .reservation-row')).to_have_count(1);expect(page.locator('#previous-page')).to_be_disabled();expect(page.locator('#next')).to_be_disabled();expect(page.locator('#search-result')).to_contain_text('صفحه ۱');page.locator('#clear-search').click();expect(page.locator('#rows .reservation-row')).to_have_count(20)
        check(db+' WF-REG-05 actual 21 held reservations browse forward back search and reset without duplicate rows',True)
        # Ordinary manager UI, same disposable event. No external payment or SMS.
        for category,last,quantity in [('invited','دعوتی',3),('free','رایگان',2)]:
            page.locator('#jump-sale').click();expect(page.locator('#registration-category')).to_be_visible();page.locator('#first').fill('گروه آزمایشی');page.locator('#last').fill(last);page.locator('#quantity').fill(str(quantity));page.locator('#registration-category').select_option(category);expect(page.locator('#complimentary-reason')).to_be_visible();expect(page.locator('#quote')).to_contain_text('۰ تومان');expect(page.locator('#manual-discount')).to_be_hidden();expect(page.locator('#promo-code')).to_be_hidden()
            if category=='invited':
                expect(page.locator('#inviter')).to_be_visible();page.locator('#submit-hold').click();expect(page.locator('#inviter')).to_be_focused();page.locator('#inviter').fill('سکنا آزمایشی')
            else:expect(page.locator('#inviter')).to_be_hidden()
            page.locator('#submit-hold').click();expect(page.locator('#complimentary-reason')).to_be_focused();page.locator('#complimentary-reason').fill('ثبت آزمایشی بدون دریافت وجه');shot('registration-'+category)
            page.locator('#submit-hold').click();expect(page.locator('#recent-reservation-action')).to_have_text('ادامه برای تأیید همین رزرو');page.locator('#recent-reservation-action').click();expect(page.locator('#confirm')).to_be_visible();expect(page.locator('#payment-fields')).to_be_hidden();expect(page.locator('#confirm-due')).to_contain_text('۰ تومان');expect(page.locator('#submit-confirm')).to_be_disabled();page.locator('#ack').check();page.locator('#submit-confirm').click();expect(page.locator('#recent-reservation-action')).to_have_text('نمایش بلیت همین رزرو');page.locator('#recent-reservation-action').click();expect(page.locator('#ticket-card')).to_be_visible();expect(page.locator('#ticket-full[data-ready="true"]')).to_be_visible(timeout=15000);shot('registration-'+category+'-ticket');page.locator('#ticket-close').click()
            rows=api('registration/page',{'event':pid,'after':None,'limit':20,'query':'گروه آزمایشی '+last})['rows'];assert len(rows)==1 and rows[0]['category']==category and rows[0]['quantity']==quantity and rows[0]['status']=='confirmed' and rows[0]['amount_irr']=='0' and rows[0]['complimentary_reason']=='ثبت آزمایشی بدون دریافت وجه';assert rows[0]['inviter']==('سکنا آزمایشی' if category=='invited' else None);ticket=api('ticket/retrieve',{'event':pid,'reservation':rows[0]['id']});assert api('qr/preview',{'event':pid,'token':ticket['token']})['quantity']==quantity
            check(db+' REG-03 '+category+' group uses exact quantity and zero amount, explicit confirmation and real ticket',True)
        for method in ('card_to_card','pos'):
            page.locator('#jump-sale').click();page.locator('#first').fill('پرداخت آزمایشی');page.locator('#last').fill(method);page.locator('#quantity').fill('1');page.locator('#source').select_option('in_person');page.locator('#submit-hold').click();expect(page.locator('#recent-reservation-action')).to_have_text('ادامه برای تأیید همین رزرو');page.locator('#recent-reservation-action').click();page.locator('#received-full').click();page.locator('#method').select_option(method);page.locator('#reference').fill('QA'+method);page.locator('#ack').check();expect(page.locator('#submit-confirm')).to_be_enabled();page.locator('#submit-confirm').click();expect(page.locator('#recent-reservation-action')).to_have_text('نمایش بلیت همین رزرو');rows=api('registration/page',{'event':pid,'after':None,'limit':20,'query':'پرداخت آزمایشی '+method})['rows'];assert len(rows)==1 and rows[0]['status']=='confirmed' and rows[0]['amount_irr']=='6500000';check(db+' REG-04 '+method+' explicit exact amount and confirmation',True)
        # REP-01: use the same already-created real free, invited and paid groups.
        # No additional reservation, payment, coupon or service mutation.
        mixed=api('report/summary',{'event':pid})
        assert mixed['paid_people']==2 and mixed['free_people']==2 and mixed['invited_people']==3 and mixed['confirmed_people']==7
        assert mixed['confirmed_bookings']==4 and mixed['admitted_people']==0 and mixed['remaining_people']==7
        assert mixed['finance']['sales_irr']=='13000000' and mixed['finance']['receipts_irr']=='13000000' and mixed['finance']['refunds_irr']=='0' and mixed['finance']['net_irr']=='13000000'
        page.goto(asset('reports.html')+'#event='+pid);expect(page.locator('#report')).to_be_visible();expect(page.locator('#event')).to_have_value(pid)
        page.locator('#booking-breakdown > summary').click()
        for label,value in [('پولی','۲'),('رایگان','۲'),('دعوتی','۳')]:expect(metric_value('categories',label)).to_have_text(value)
        expect(metric_value('capacity','نفرات قطعی')).to_have_text('۷')
        expect(page.locator('#finance .report-net strong')).to_have_text('۱٬۳۰۰٬۰۰۰')
        for width in (390,1440):
            prior=page.viewport_size;page.set_viewport_size({'width':width,'height':900})
            page.locator('#categories').scroll_into_view_if_needed();assert page.evaluate('document.documentElement.scrollWidth<=innerWidth+1')
            if evidence is not None:page.screenshot(path=str(evidence/(db+'-report-mixed-category-'+str(width)+'.png')),animations='disabled')
            page.set_viewport_size(prior)
        check(db+' REP-01 actual paid free invited groups reconcile report categories, confirmed people and exact ledger without additional mutation',True)

        # REG-01/02/03: isolated staff workbench event; no effect on the earlier
        # accepted mixed ledger/pagination fixture. Only ordinary installed APIs.
        page.goto(asset('events.html',manage='1'));expect(page.locator('#new')).to_be_visible()
        page.locator('#new').click();page.locator('#title').fill('آزمایش مستقل ظرفیت و تخفیف');page.locator('#venue').fill('سالن نمونه')
        page.locator('#capacity').fill('5');page.locator('#price').fill('650000')
        page.locator('#start-date summary').click();page.locator('#start-date').get_by_role('button',name='ماه بعد').click();page.locator('#start-date .jalali-grid button').first.click()
        page.locator('#start-time-hour').select_option('17');page.locator('#end-time-hour').select_option('19')
        page.once('dialog',lambda dialog:dialog.accept());page.locator('#save-publish').click()
        expect(page.locator('#cards')).to_contain_text('آزمایش مستقل ظرفیت و تخفیف')
        reg_event=next(x for x in api('manage/list',{})['events'] if x['title']=='آزمایش مستقل ظرفیت و تخفیف')
        rid=reg_event['id']
        # Setup uses the same durable management receipt protocol as the actual UI.
        code_payload={'id':rid,'version':reg_event['version'],'action':'code_create','code':'STAFFQA25','kind':'percent','value':'25','max_uses':1,'expires_at':reg_event['ends_at'][:16],'receipt_key':uuid.uuid4().hex}
        code_marker={'key':code_payload['receipt_key'],'scope':'manage-code','id':rid,'version':reg_event['version'],'digest':hashlib.sha256(('/api/manage/action\n'+json.dumps(code_payload,separators=(',',':'),ensure_ascii=False)).encode()).hexdigest()}
        begun=api('manage/begin',code_marker);assert begun['pending']==code_marker
        created=api('manage/action',code_payload);assert created['id']==rid and created['version']==reg_event['version']+1
        api('manage/ack',code_marker)
        assert api('manage/pending',{})['pending'] is None
        base_report=api('report/summary',{'event':rid})
        assert base_report['capacity']==5 and base_report['held_people']==0 and base_report['confirmed_people']==0
        def reg_url(value,name):
            u=urllib.parse.urlsplit(value)
            return u.path.endswith('/api/'+name) or urllib.parse.parse_qs(u.query).get('route')==[name]
        def reg_response(response,name):
            return response.request.method=='POST' and reg_url(response.url,name)
        def reg_row(first,last):
            rows=api('registration/page',{'event':rid,'after':None,'limit':20,'query':first+' '+last})['rows']
            assert len(rows)==1
            return rows[0]
        page.goto(asset('registration.html')+'#event='+rid)
        expect(page.locator('#event')).to_have_value(rid);expect(page.locator('#hold')).to_be_visible()
        page.locator('#source').select_option('in_person');page.locator('#event').select_option(eid)
        expect(page.locator('#note')).to_contain_text('پیش‌نویس رویداد قبلی در همین صفحه محفوظ است')
        expect(page.locator('#source')).to_have_value('whatsapp');page.locator('#event').select_option(rid)
        expect(page.locator('#source')).to_have_value('in_person');page.locator('#source').select_option('whatsapp')
        check(db+' REG-01 channel-only draft restored without personal data',True)
        # Published tariffs are immutable. Create an independent draft with two
        # tariffs before publication, then change the allowed automatic offer
        # while an ordinary sale draft is parked in another event.
        draft_event=str(uuid.uuid4())
        api('manage/save',{'id':draft_event,'version':0,'title':'آزمون تعرفه و پیش نویس ۱۴۳','venue':'آزمایشگاه','starts_at':reg_event['starts_at'][:16],'ends_at':reg_event['ends_at'][:16],'capacity':10,'slug':'qa-draft-tariff-143','summary':'synthetic','price_irr':'6500000'})
        def reg_manage(scope,extra):
            version=next(x['version'] for x in api('manage/list',{})['events'] if x['id']==draft_event)
            body={'id':draft_event,'version':version,**extra,'receipt_key':uuid.uuid4().hex}
            marker={'key':body['receipt_key'],'scope':scope,'id':draft_event,'version':version,'digest':hashlib.sha256(('/api/manage/action\n'+json.dumps(body,separators=(',',':'),ensure_ascii=False)).encode()).hexdigest()}
            assert api('manage/begin',marker)['pending']==marker
            result=api('manage/action',body);assert result['version']==version+1
            api('manage/ack',marker);return result
        second=reg_manage('manage-tariff',{'action':'tariff_save','type_id':None,'name':'تعرفه مستقل آزمایشی ۱۴۳','price_irr':'4000000','enabled':True})['type_id']
        reg_manage('manage-action',{'action':'publish_open'})
        page.goto(asset('registration.html')+'#event='+draft_event)
        expect(page.locator('#type option')).to_have_count(2)
        default_type=page.locator('#type').input_value();alternative=next(x for x in api('registration/catalog',{'event':draft_event})['types'] if x['id']!=default_type)['id']
        page.locator('#type').select_option(alternative)
        page.locator('#event').select_option(eid);expect(page.locator('#note')).to_contain_text('پیش‌نویس رویداد قبلی در همین صفحه محفوظ است')
        page.locator('#event').select_option(draft_event);expect(page.locator('#type')).to_have_value(alternative)
        check(db+' REG-01 type-only draft restored in installed browser',True)
        page.locator('#type').select_option(second);page.locator('#first').fill('پیش نویس تغییر شرایط فروش');page.locator('#quantity').fill('2')
        page.locator('#event').select_option(eid);expect(page.locator('#note')).to_contain_text('پیش‌نویس رویداد قبلی در همین صفحه محفوظ است')
        reg_manage('manage-offers',{'action':'offers','group_min':2,'group_percent':10,'gift_paid':0,'gift_free':0})
        page.locator('#event').select_option(draft_event);expect(page.locator('#note')).to_contain_text('تعرفه یا شرایط فروش تغییر کرده است')
        expect(page.locator('#first')).to_have_value('پیش نویس تغییر شرایط فروش');expect(page.locator('#type')).to_have_value('')
        assert page.locator('#quantity').input_value() in ('۱','1') and page.locator('#quote').text_content()==''
        assert api('report/summary',{'event':draft_event})['held_people']==0
        check(db+' REG-01 actual pricing policy change restores identity but requires explicit new type and quantity',True)
        shot('reg01-changed-pricing-policy')
        page.locator('#type').select_option(second);page.locator('#quantity').fill('2')
        expect(page.locator('#quote')).to_contain_text('۷۲۰٬۰۰۰ تومان')
        before_quote=api('report/summary',{'event':draft_event})
        if not page.locator('#sale-options').evaluate('e=>e.open'):page.locator('#sale-options summary').click()
        with page.expect_response(lambda r:reg_response(r,'registration/code-quote')) as no_code:
            page.locator('#code-preview').click()
        assert no_code.value.status==200 and no_code.value.json()=={'event':draft_event,'quantity':2,'gross_irr':'8000000','discount_irr':'800000','amount_irr':'7200000','code_applied':None}
        expect(page.locator('#quote')).to_contain_text('پیشنهاد خودکار')
        page.locator('#last').fill('آزمون اعتبارسنجی')
        page.locator('#discount-kind').select_option('percent');page.locator('#discount-value').fill('100')
        page.locator('#submit-hold').click()
        expect(page.locator('#discount-value')).to_have_attribute('aria-invalid','true');expect(page.locator('#discount-value')).to_be_focused()
        page.locator('#discount-value').fill('20');page.locator('#discount-reason').fill('')
        expect(page.locator('#quote')).to_contain_text('۶۴۰٬۰۰۰ تومان')
        page.locator('#submit-hold').click()
        expect(page.locator('#discount-reason')).to_have_attribute('aria-invalid','true');expect(page.locator('#discount-reason')).to_be_focused()
        after_quote=api('report/summary',{'event':draft_event})
        assert after_quote['held_people']==before_quote['held_people']==0 and after_quote['finance']==before_quote['finance']
        check(db+' REG-03 exact no-code group preview, manual error focus and nonstacking without mutation',True)
        page.once('dialog',lambda dialog:dialog.accept());page.goto(asset('registration.html')+'#event='+rid)
        expect(page.locator('#event')).to_have_value(rid);expect(page.locator('#hold')).to_be_visible()
        # REG-01: an unsent ordinary draft stays in this authenticated page, not browser storage.
        page.locator('#first').fill('نام مصنوعی پیش نویس ۱۴۱');page.locator('#last').fill('آزمون بازگشت')
        page.locator('#quantity').fill('2');page.locator('#source').select_option('in_person')
        draft_type=page.locator('#type').input_value();draft_quote=page.locator('#quote').text_content()
        page.locator('#event').select_option(eid)
        expect(page.locator('#note')).to_contain_text('پیش‌نویس رویداد قبلی در همین صفحه محفوظ است')
        expect(page.locator('#first')).to_have_value('');expect(page.locator('#source')).to_have_value('whatsapp')
        page.locator('#event').select_option(rid)
        expect(page.locator('#note')).to_contain_text('پیش‌نویس همین رویداد بازگردانده شد')
        expect(page.locator('#first')).to_have_value('نام مصنوعی پیش نویس ۱۴۱')
        expect(page.locator('#last')).to_have_value('آزمون بازگشت')
        expect(page.locator('#quantity')).to_have_value('2');expect(page.locator('#source')).to_have_value('in_person')
        assert page.locator('#type').input_value()==draft_type and page.locator('#quote').text_content()==draft_quote
        assert 'نام مصنوعی پیش نویس ۱۴۱' not in page.evaluate("JSON.stringify([localStorage,sessionStorage])")
        after_draft=api('report/summary',{'event':rid})
        assert after_draft['held_people']==0 and after_draft['confirmed_people']==0 and after_draft['finance']==base_report['finance']
        check(db+' REG-01 ordinary event draft restored with exact current tariff and no reservation/payment write',True)
        shot('reg01-unsent-draft-returned')
        page.locator('#first').fill('ظرفیت آزمایشی');page.locator('#last').fill('تلاش دوباره')
        page.locator('#source').select_option('in_person');page.locator('#quantity').fill('6')
        with page.expect_response(lambda r:reg_response(r,'hold')) as rejected:
            page.locator('#submit-hold').click()
        assert rejected.value.status==409 and rejected.value.json()=={'error':'capacity_insufficient'}
        expect(page.locator('#note')).to_contain_text('ظرفیت کافی نیست')
        expect(page.locator('#pending-review')).to_be_hidden();expect(page.locator('#submit-hold')).to_be_enabled()
        expect(page.locator('#first')).to_have_value('ظرفیت آزمایشی');expect(page.locator('#last')).to_have_value('تلاش دوباره')
        assert page.evaluate("sessionStorage.getItem(location.pathname.replace(/[^/]+$/, '')+'registration-pending-v1')===null")
        rejected_report=api('report/summary',{'event':rid})
        assert rejected_report['held_people']==0 and rejected_report['confirmed_people']==0 and rejected_report['finance']==base_report['finance']
        shot('reg02-capacity-rejected')
        # Retry exactly once, with a genuine successful commit whose response is
        # deliberately lost in the browser. The server transaction is not mocked.
        page.locator('#quantity').fill('1')
        page.evaluate("""()=>{const q=window.__qaRegHold={original:window.fetch,calls:0,result:null,body:null};
            window.fetch=async(...args)=>{const u=new URL(String(args[0]),location.href),r=await q.original(...args);
                if((u.pathname.endsWith('/api/hold')||u.searchParams.get('route')==='hold')&&args[1]?.method==='POST'){
                    q.calls++;if(q.calls===1){q.body=JSON.parse(args[1].body);q.result=await r.clone().json();q.status=r.status;throw Error('QA lost committed response');}}
                return r;};}""")
        receipts=[]
        def record_reg_receipt(req):
            if req.method=='POST' and reg_url(req.url,'registration/review') and req.post_data_json['mode'] in ('read','ack'):receipts.append(req.post_data_json)
        page.on('request',record_reg_receipt)
        try:
            page.locator('#submit-hold').click();expect(page.locator('#pending-review')).to_be_visible()
            expect(page.locator('#pending-review-check')).to_be_enabled()
            lost=page.evaluate("()=>({body:window.__qaRegHold.body,result:window.__qaRegHold.result,status:window.__qaRegHold.status})")
            assert lost['status']==200 and lost['result']['status']=='held' and lost['result']['quantity']==1 and lost['result']['amount_irr']=='6500000'
            assert lost['body']['event']==rid and lost['body']['quantity']==1
            marker=api('registration/pending',{})['pending']
            assert marker=={'event':rid,'key':lost['body']['key'],'route':'/api/hold','reservation':None,'paid':False}
            cross=ctx.new_page()
            try:
                cross.goto(asset('registration.html')+'#event='+eid)
                expect(cross.locator('#pending-review-text')).not_to_contain_text(marker['key']);expect(cross.locator('#pending-review-reference')).not_to_have_attribute('open','');cross.locator('#pending-review-reference summary').click();expect(cross.locator('#pending-review-key')).to_have_text(marker['key'])
                expect(cross.locator('#submit-hold')).to_be_disabled()
                assert marker['key'] not in cross.evaluate('JSON.stringify([localStorage,sessionStorage])')
                check(db+' REG-08 independent tab sees exact committed server marker without local storage',True)
            finally:cross.close()
            expect(page.locator('#submit-hold')).to_be_disabled()
            page.once('dialog',lambda dialog:dialog.accept());page.locator('#event').select_option(eid)
            expect(page.locator('#event')).to_have_value(eid);expect(page.locator('#pending-review')).to_be_visible()
            expect(page.locator('#submit-hold')).to_be_disabled();expect(page.locator('#pending-review-check')).to_be_enabled()
            assert api('registration/pending',{})['pending']==marker
            shot('reg01-other-event-unresolved')
            page.locator('#pending-review-check').click();expect(page.locator('#pending-review')).to_be_hidden()
            expect(page.locator('#event')).to_have_value(rid);expect(page.locator('#note')).to_contain_text('رسید ثبت درخواست قبلی تأیید شد')
            assert receipts==[{'key':marker['key'],'mode':'read'},{'key':marker['key'],'mode':'ack'}] and api('registration/pending',{})['pending'] is None
            assert page.evaluate("window.__qaRegHold.calls")==1
            assert page.evaluate("sessionStorage.getItem(location.pathname.replace(/[^/]+$/, '')+'registration-pending-v1')===null")
            actual=reg_row('ظرفیت آزمایشی','تلاش دوباره')
            assert actual['id']==lost['result']['reservation_id'] and actual['status']=='held' and actual['quantity']==1 and actual['amount_irr']=='6500000'
            report=api('report/summary',{'event':rid})
            assert report['held_people']==1 and report['confirmed_people']==0 and report['finance']==base_report['finance']
            check(db+' REG-02 actual staff capacity rollback and corrected retry creates one hold only',True)
            check(db+' REG-01 event switch retains original unresolved hold and reconciles exact original receipt without repeated mutation',True)
            shot('reg01-original-receipt-restored')
        finally:
            page.remove_listener('request',record_reg_receipt)
            page.evaluate("()=>{window.fetch=window.__qaRegHold.original;delete window.__qaRegHold;}")
        # Actual manual discount and code hold, distinct authenticated endpoints.
        for mode,last,expected_delta,expected_amount in [('discount-hold','تخفیف دستی','1300000','5200000'),('code-hold','کد تخفیف','1625000','4875000')]:
            page.locator('#jump-sale').click();expect(page.locator('#hold')).to_be_visible()
            page.locator('#first').fill('آزمایش قیمت');page.locator('#last').fill(last)
            page.locator('#quantity').fill('1')
            if not page.locator('#sale-options').evaluate('(e)=>e.open'):page.locator('#sale-options > summary').click()
            if mode=='discount-hold':
                expect(page.locator('#discount-kind')).to_be_visible();page.locator('#discount-kind').select_option('percent')
                page.locator('#discount-value').fill('20');page.locator('#discount-reason').fill('تخفیف آزمایشی کارکنان')
                expect(page.locator('#promo-code')).to_be_hidden()
            else:
                expect(page.locator('#promo-code')).to_be_visible();page.locator('#promo-code').fill('STAFFQA25')
                before_quote=api('report/summary',{'event':rid})
                before_pending=api('registration/pending',{})
                before_rows=api('registration/page',{'event':rid,'after':None,'limit':20})
                assert before_pending['pending'] is None and before_rows['next'] is None
                with page.expect_response(lambda r:reg_response(r,'registration/code-quote')) as quote_response:
                    page.locator('#code-preview').click()
                assert quote_response.value.status==200
                q=quote_response.value.json();assert q=={'event':rid,'quantity':1,'gross_irr':'6500000','discount_irr':expected_delta,'amount_irr':expected_amount,'code_applied':True}
                expect(page.locator('#quote')).to_contain_text('پیش‌نمایش سرور');expect(page.locator('#note')).to_contain_text('هنوز رزرو ثبت نشده')
                after_quote=api('report/summary',{'event':rid})
                after_pending=api('registration/pending',{})
                after_rows=api('registration/page',{'event':rid,'after':None,'limit':20})
                only_time=quote_read_witness(before_quote,after_quote,before_pending,after_pending,before_rows,after_rows)
                # Reproduce the exact clock-boundary case even if this quote
                # happened within one second. No business commands are sent.
                if not only_time:
                    import time
                    time.sleep(1.1)
                    assert quote_read_witness(after_quote,api('report/summary',{'event':rid}),after_pending,api('registration/pending',{}),after_rows,api('registration/page',{'event':rid,'after':None,'limit':20})), 'read timestamp did not advance across clock boundary'
                check(db+' REG-03 exact quote witness isolates read time and preserves every business field, full rows and empty pending state',True)
                check(db+' REG-03 exact server coupon preview is read only and does not consume code',True)
                shot('reg03-code-preview')
            with page.expect_response(lambda r:reg_response(r,mode)) as response:
                page.locator('#submit-hold').click()
            assert response.value.status==200
            result=response.value.json();assert result['status']=='held' and result['quantity']==1 and result['gross_irr']=='6500000' and result['discount_irr']==expected_delta and result['amount_irr']==expected_amount
            expect(page.locator('#recent-reservation-action')).to_have_text('ادامه برای تأیید همین رزرو')
            row=reg_row('آزمایش قیمت',last)
            assert row['id']==result['reservation_id'] and row['status']=='held' and row['amount_irr']==expected_amount and row['discount_irr']==expected_delta
            if mode=='discount-hold':assert row['manual_discount_reason']=='تخفیف آزمایشی کارکنان'
            else:assert result['code_applied'] is True and row['automatic_offer']['kind']=='code' and row['automatic_offer']['code']=='STAFFQA25'
            page.locator('#recent-reservation-action').click();expect(page.locator('#confirm')).to_be_visible()
            expect(page.locator('#submit-confirm')).to_be_disabled();expect(page.locator('#received')).to_have_value('')
            shot('reg03-'+mode)
            # Do not confirm money merely to test price. Leave the isolated holds intact.
            page.goto(asset('registration.html')+'#event='+rid)
            expect(page.locator('#event')).to_have_value(rid);expect(page.locator('#hold')).to_be_visible()
        report=api('report/summary',{'event':rid})
        assert report['held_people']==3 and report['confirmed_people']==0 and report['finance']==base_report['finance']
        check(db+' REG-03 staff manual discount and code hold exact price and durable row without financial confirmation',True)
        # REG-08: abort before the business command reaches the installed server.
        page.locator('#jump-sale').click();page.locator('#first').fill('آزمون ایمنی');page.locator('#last').fill('مرحله ۱۴۲');page.locator('#quantity').fill('1')
        missed=[];hold_match=lambda u:reg_url(u,'hold')
        def miss_hold(route):
            missed.append(route.request.post_data_json);route.abort('failed')
        page.route(hold_match,miss_hold)
        try:
            page.locator('#submit-hold').click();expect(page.locator('#pending-review-fence')).to_be_visible();expect(page.locator('#pending-review-fence')).to_be_enabled()
        finally:page.unroute(hold_match,miss_hold)
        assert len(missed)==1
        pending=api('registration/pending',{});assert pending['outcome']=={'state':'unknown'} and pending['pending']['key']==missed[0]['key']
        other_tab=ctx.new_page()
        def post(tab,op,body,protected=False):
            return tab.evaluate("""async ({op,body,protectedWrite})=>{const s=await fetch('api/session').then(r=>r.json());const headers={'Content-Type':'application/json','X-CSRF-Token':s.csrf};if(protectedWrite)headers['X-Sokna-Registration-Intent']='1';const r=await fetch('api/'+op,{method:'POST',headers,body:JSON.stringify(body)});return [r.status,await r.json()]}""",{'op':op,'body':body,'protectedWrite':protected})
        try:
            other_tab.goto(asset('registration.html')+'#event='+rid)
            expect(other_tab.locator('#pending-review-text')).not_to_contain_text(missed[0]['key']);expect(other_tab.locator('#pending-review-reference')).not_to_have_attribute('open','');other_tab.locator('#pending-review-reference summary').click();expect(other_tab.locator('#pending-review-key')).to_have_text(missed[0]['key'])
            expect(other_tab.locator('#submit-hold')).to_be_disabled()
            assert post(other_tab,'registration/begin',{'route':'/api/hold','command':dict(missed[0],key=uuid.uuid4().hex)})[0]==409
            assert post(other_tab,'hold',dict(missed[0],quantity=2),True)[0]==409
            assert post(other_tab,'hold',dict(missed[0],key=uuid.uuid4().hex))[0]==409
            other_tab.locator('#pending-review-check').click();expect(other_tab.locator('#pending-review-fence')).to_be_visible()
            assert api('registration/pending',{})['outcome']=={'state':'unknown'}
        finally:other_tab.close()
        page.once('dialog',lambda d:d.accept());page.locator('#pending-review-fence').click();expect(page.locator('#pending-review')).to_be_hidden()
        assert api('registration/pending',{})['pending'] is None
        assert post(page,'hold',missed[0],True)[0]==409
        assert api('registration/review',{'key':missed[0]['key'],'mode':'read'})['outcome']=={'state':'fenced'}
        assert api('report/summary',{'event':rid})['held_people']==3
        check(db+' REG-08 abort before write blocks other keys and altered command, UNKNOWN until exact fence, delayed original rejected',True)
        # REG-03: exhausted code does not become an unknown success or consume capacity.
        if not page.locator('#sale-options').evaluate('(e)=>e.open'):page.locator('#sale-options > summary').click()
        page.locator('#promo-code').fill('STAFFQA25')
        with page.expect_response(lambda r:reg_response(r,'registration/code-quote')) as unavailable_quote:
            page.locator('#code-preview').click()
        assert unavailable_quote.value.status==409 and unavailable_quote.value.json()=={'error':'code_unavailable'}
        expect(page.locator('#note')).to_contain_text('کد تخفیف معتبر یا قابل مصرف نیست');expect(page.locator('#promo-code')).to_have_value('STAFFQA25')
        assert api('report/summary',{'event':rid})['held_people']==3 and api('registration/pending',{})['pending'] is None
        check(db+' REG-03 exhausted code preview retains form and does not write',True)
        page.locator('#submit-hold').click()
        expect(page.locator('#note')).to_contain_text('کد تخفیف معتبر یا قابل مصرف نیست')
        expect(page.locator('#promo-code')).to_have_value('STAFFQA25');expect(page.locator('#pending-review')).to_be_hidden()
        assert api('report/summary',{'event':rid})['held_people']==3
        page.locator('#promo-code').fill('');page.locator('#submit-hold').click()
        expect(page.locator('#recent-reservation-action')).to_have_text('ادامه برای تأیید همین رزرو')
        row=reg_row('آزمون ایمنی','مرحله ۱۴۲');assert row['amount_irr']=='6500000' and row['status']=='held'
        check(db+' REG-03 exhausted code retains draft and corrected retry creates one hold only',True)
        page.locator('#recent-reservation-action').click();page.locator('#received-full').click();page.locator('#method').select_option('cash');page.locator('#ack').check()
        page.evaluate("""()=>{const q=window.__qa142Confirm={original:window.fetch,count:0};window.fetch=async(...args)=>{const u=new URL(String(args[0]),location.href),r=await q.original(...args);if((u.pathname.endsWith('/api/confirm')||u.searchParams.get('route')==='confirm')&&args[1]?.method==='POST'){q.count++;q.body=JSON.parse(args[1].body);q.status=r.status;q.receipt=await r.clone().json();throw Error('QA lost committed confirmation');}return r;};}""")
        page.locator('#submit-confirm').click();expect(page.locator('#pending-review')).to_be_visible();expect(page.locator('#pending-review-check')).to_be_enabled()
        lost_confirm=page.evaluate("()=>({count:window.__qa142Confirm.count,body:window.__qa142Confirm.body,status:window.__qa142Confirm.status,receipt:window.__qa142Confirm.receipt})")
        assert lost_confirm['count']==1 and lost_confirm['status']==200 and lost_confirm['receipt']['reservation_id']==row['id']
        page.evaluate("()=>{window.fetch=window.__qa142Confirm.original;delete window.__qa142Confirm;}")
        key=lost_confirm['body']['key']
        fresh_session=ctx.browser.new_context(ignore_https_errors=True,viewport={'width':390,'height':900})
        try:
            q=fresh_session.new_page();q.goto(asset('registration.html')+'#event='+rid)
            expect(q.locator('#login')).to_be_visible();q.locator('#username').fill(cfg['admin_user']);q.locator('#password').fill(cfg['admin_password']);q.locator('#login button').click()
            expect(q.locator('#pending-review-text')).not_to_contain_text(key);expect(q.locator('#pending-review-reference')).not_to_have_attribute('open','');q.locator('#pending-review-reference summary').click();expect(q.locator('#pending-review-key')).to_have_text(key);expect(q.locator('#submit-hold')).to_be_disabled()
            q.locator('#pending-review-check').click();expect(q.locator('#pending-review')).to_be_hidden()
            expect(q.locator('#note')).to_contain_text('رسید ثبت درخواست قبلی تأیید شد')
            assert api('registration/review',{'key':key,'mode':'read'})['outcome']['receipt']==lost_confirm['receipt']
            assert key not in q.evaluate('JSON.stringify([localStorage,sessionStorage])')
        finally:fresh_session.close()
        page.locator('#pending-review-check').click();expect(page.locator('#pending-review')).to_be_hidden()
        assert api('report/summary',{'event':rid})['finance']['receipts_irr']=='6500000'
        assert reg_row('آزمون ایمنی','مرحله ۱۴۲')['status']=='confirmed'
        assert api('ticket/retrieve',{'event':rid,'reservation':row['id']})['token']
        assert post(page,'confirm',lost_confirm['body'],True)[1]==lost_confirm['receipt']
        assert api('report/summary',{'event':rid})['finance']['receipts_irr']=='6500000'
        check(db+' REG-08 committed confirmation recovered in fresh login and original tab with exact receipt and one payment',True)
        shot('reg08-confirm-recovered')
        # REG-01/02 delta: reuse the existing genuine limited identity, with three
        # isolated disposable events (two allowed, one inaccessible). Keep earlier
        # accepted manager and staff controls unchanged.
        event_a,event_b,forbidden_event=fresh
        limited=ctx.browser.new_context(ignore_https_errors=True,viewport={'width':390,'height':900})
        try:
            p=limited.new_page();p.goto(asset('registration.html'));expect(p.locator('#login')).to_be_visible()
            p.locator('#username').fill(staff);p.locator('#password').fill('Synthetic staff password 1405!');p.locator('#login button').click();expect(p.locator('#work')).to_be_visible()
            caps=p.evaluate("async()=>await fetch('api/session').then(r=>r.json())")
            assert caps['authenticated'] and caps['nav_registration'] and not caps['nav_reports'] and not caps.get('ticket_management',False)
            expect(p.locator('#event option[value="'+event_a+'"]')).to_have_count(1);expect(p.locator('#event option[value="'+event_b+'"]')).to_have_count(1);expect(p.locator('#event option[value="'+forbidden_event+'"]')).to_have_count(0)
            reference={e:api('registration/catalog',{'event':e})['types'] for e in fresh}
            assert all(len(types)==1 and types[0]['price_irr']==scoped_price_irr for types in reference.values()),reference
            before={e:api('report/summary',{'event':e}) for e in fresh}
            assert all(x['held_people']==0 and x['confirmed_people']==0 for x in before.values())
            p.locator('#event').select_option(event_a);expect(p.locator('#hold')).to_be_visible()
            expect(p.locator('#manual-discount')).to_be_hidden();expect(p.locator('#complimentary-choice')).to_be_hidden()
            assert p.evaluate("""async ({event,type})=>{const s=await fetch('api/session').then(r=>r.json());const r=await fetch('api/registration/code-quote',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrf},body:JSON.stringify({event,type,quantity:1,code:'STAFFQA25'})});return r.status}""",{'event':forbidden_event,'type':reference[forbidden_event][0]['id']})==403
            check(db+' REG-03 limited actual UI hides privileged discount and complimentary controls and rejects foreign quote',True)
            p.locator('#first').fill('آزمایش نقش محدود');p.locator('#last').fill('رد ظرفیت و رسید');p.locator('#source').select_option('in_person');p.locator('#quantity').fill('6')
            writes=[];receipts=[]
            def trace_limited(req):
                if req.method=='POST' and reg_url(req.url,'hold'):writes.append(req.post_data_json)
                if req.method=='POST' and reg_url(req.url,'registration/review') and req.post_data_json['mode'] in ('read','ack'):receipts.append(req.post_data_json)
            p.on('request',trace_limited)
            with p.expect_response(lambda r:reg_response(r,'hold')) as rejected:
                p.locator('#submit-hold').click()
            assert rejected.value.status==409 and rejected.value.json()=={'error':'capacity_insufficient'}
            expect(p.locator('#note')).to_contain_text('ظرفیت کافی نیست');expect(p.locator('#pending-review')).to_be_hidden();expect(p.locator('#submit-hold')).to_be_enabled();expect(p.locator('#first')).to_have_value('آزمایش نقش محدود');expect(p.locator('#last')).to_have_value('رد ظرفیت و رسید')
            assert len(writes)==1 and not receipts
            rejected_report=api('report/summary',{'event':event_a});assert rejected_report['held_people']==0 and rejected_report['confirmed_people']==0 and rejected_report['finance']==before[event_a]['finance']
            p.locator('#quantity').fill('1')
            p.evaluate("""()=>{const q=window.__scopedRegDelta={original:window.fetch,count:0};window.fetch=async(...args)=>{const u=new URL(String(args[0]),location.href),r=await q.original(...args);if((u.pathname.endsWith('/api/hold')||u.searchParams.get('route')==='hold')&&args[1]?.method==='POST'){q.count++;if(q.count===1){q.body=JSON.parse(args[1].body);q.status=r.status;q.result=await r.clone().json();throw Error('QA lost actual response');}}return r;};}""")
            p.locator('#submit-hold').click();expect(p.locator('#pending-review-check')).to_be_enabled()
            lost=p.evaluate("()=>({body:window.__scopedRegDelta.body,status:window.__scopedRegDelta.status,result:window.__scopedRegDelta.result})")
            # Independently read the committed line total before deciding whether the response is correct.
            stored=api('registration/page',{'event':event_a,'after':None,'limit':20,'query':'آزمایش نقش محدود رد ظرفیت و رسید'})['rows']
            witness={'http':lost['status'],'response_status':lost['result'].get('status'),'response_quantity':lost['result'].get('quantity'),'response_irr':lost['result'].get('amount_irr'),'catalog_irr':reference[event_a][0]['price_irr'],'stored_rows':len(stored),'stored_irr':[x['amount_irr'] for x in stored],'stored_discount_irr':[x['discount_irr'] for x in stored]}
            print('SCOPED_REG_AMOUNT_WITNESS '+json.dumps(witness,sort_keys=True),flush=True)
            assert lost['status']==200 and lost['result']['status']=='held' and lost['result']['quantity']==1 and lost['result']['amount_irr']==scoped_price_irr,witness
            assert lost['body']['type']==reference[event_a][0]['id'] and len(stored)==1 and stored[0]['id']==lost['result']['reservation_id'] and stored[0]['quantity']==1 and stored[0]['amount_irr']==scoped_price_irr and stored[0]['discount_irr']=='0' and stored[0]['status']=='held',witness
            assert len(writes)==2 and writes[0]['key']!=writes[1]['key'] and writes[1]==lost['body'] and lost['body']['event']==event_a
            marker={'event':event_a,'key':lost['body']['key'],'route':'/api/hold','reservation':None,'paid':False};read_marker="""async()=>{const s=await fetch('api/session').then(r=>r.json());return (await fetch('api/registration/pending',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrf},body:'{}'}).then(r=>r.json())).pending;}"""
            assert p.evaluate(read_marker)==marker;expect(p.locator('#submit-hold')).to_be_disabled()
            p.once('dialog',lambda d:d.accept());p.locator('#event').select_option(event_b);expect(p.locator('#event')).to_have_value(event_b);expect(p.locator('#pending-review')).to_be_visible();expect(p.locator('#submit-hold')).to_be_disabled();assert p.evaluate(read_marker)==marker
            if evidence is not None:p.screenshot(path=str(evidence/(db+'-scoped-reg-other-event-pending.png')),animations='disabled')
            p.locator('#pending-review-check').click();expect(p.locator('#pending-review')).to_be_hidden();expect(p.locator('#event')).to_have_value(event_a);expect(p.locator('#note')).to_contain_text('رسید ثبت درخواست قبلی تأیید شد')
            assert receipts==[{'key':marker['key'],'mode':'read'},{'key':marker['key'],'mode':'ack'}] and len(writes)==2 and p.evaluate(read_marker) is None
            rows=api('registration/page',{'event':event_a,'after':None,'limit':20,'query':'آزمایش نقش محدود رد ظرفیت و رسید'})['rows']
            assert len(rows)==1 and rows[0]['id']==lost['result']['reservation_id'] and rows[0]['status']=='held' and rows[0]['amount_irr']==scoped_price_irr and rows[0]['quantity']==1 and rows[0]['discount_irr']=='0'
            for e in fresh:
                report=api('report/summary',{'event':e});assert report['held_people']==(1 if e==event_a else 0) and report['confirmed_people']==0 and report['finance']==before[e]['finance']
            forbidden=p.evaluate("""async event=>{const s=await fetch('api/session').then(r=>r.json());const r=await fetch('api/registration/catalog',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrf},body:JSON.stringify({event})});return r.status}""",forbidden_event)
            assert forbidden==403
            if evidence is not None:p.screenshot(path=str(evidence/(db+'-scoped-reg-exact-receipt.png')),animations='disabled')
            check(db+' REG-01/02 limited registration rejects capacity and restores exact original receipt across allowed event switch without replay or foreign access',True)
            # CRM-01: use the same limited session and existing three disposable
            # events. Shared mobile is not an identity merge; forbidden event
            # is deliberately populated with the same mobile.
            mobile='+989120000000';history_ids={}
            for e,phone,first,last in [(event_a,'09120000000','نام اول','شماره مشترک'),(event_b,mobile,'نام دوم','شماره مشترک'),(forbidden_event,'00989120000000','خارج از مجوز','نباید دیده شود')]:
                typ=reference[e][0]['id'];h=api('hold',{'event':e,'type':typ,'first':first,'last':last,'phone':phone,'source':'in_person','quantity':1,'key':uuid.uuid4().hex})
                assert h['amount_irr']==scoped_price_irr;history_ids[e]=h['reservation_id']
                if e==event_b:api('confirm',{'event':e,'reservation':h['reservation_id'],'amount_irr':scoped_price_irr,'method':'cash','reference':None,'key':uuid.uuid4().hex})
            near=api('hold',{'event':event_b,'type':reference[event_b][0]['id'],'first':'شماره نزدیک','last':'نباید دیده شود','phone':'09120000001','source':'in_person','quantity':1,'key':uuid.uuid4().hex})
            assert near['amount_irr']==scoped_price_irr
            prior={e:api('report/summary',{'event':e}) for e in fresh}
            def contact(body):
                return p.evaluate("""async body=>{const s=await fetch('api/session').then(r=>r.json());const r=await fetch('api/registration/contact',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrf},body:JSON.stringify(body)});return [r.status,await r.json()]}""",body)
            status,profile=contact({'event':event_a,'phone':mobile,'after':None});assert status==200 and profile['phone']==mobile and profile['next'] is None
            assert set(x['id'] for x in profile['rows'])=={history_ids[event_a],history_ids[event_b]} and len(profile['rows'])==2
            assert {x['event']:x['status'] for x in profile['rows']}=={event_a:'held',event_b:'confirmed'}
            assert all(set(x)=={'id','event','title','starts_at','first','last','status','quantity','admitted_count'} and x['quantity']==1 and x['admitted_count']==0 for x in profile['rows'])
            assert contact({'event':forbidden_event,'phone':mobile,'after':None})[0]==403
            assert contact({'event':event_a,'phone':'0912','after':None})[0]==400
            p.locator('#jump-sale').click();expect(p.locator('#hold')).to_be_visible()
            p.locator('#phone').fill('۰۹۱۲۰۰۰۰۰۰۰');p.locator('#first').fill('نام دستی');p.locator('#last').fill('حفظ شود')
            p.locator('#contact-lookup').click();expect(p.locator('#contact-rows article')).to_have_count(2)
            expect(p.locator('#contact-title')).to_be_focused();expect(p.locator('#contact-title')).to_be_in_viewport()
            check(db+' CRM-01 contact history result receives visible keyboard focus after read without changing draft',True)
            expect(p.locator('#contact-rows')).not_to_contain_text('خارج از مجوز');expect(p.locator('#contact-rows')).not_to_contain_text('شماره نزدیک');expect(p.locator('#first')).to_have_value('نام دستی');expect(p.locator('#last')).to_have_value('حفظ شود')
            if evidence is not None:p.screenshot(path=str(evidence/(db+'-crm-scoped-history-390.png')),animations='disabled')
            pick=p.locator('#contact-rows article').filter(has_text='نام دوم').get_by_role('button',name='استفاده از این نام')
            p.once('dialog',lambda d:d.dismiss());pick.click();expect(p.locator('#first')).to_have_value('نام دستی')
            p.once('dialog',lambda d:d.accept());pick.click();expect(p.locator('#first')).to_have_value('نام دوم');expect(p.locator('#last')).to_have_value('شماره مشترک');expect(p.locator('#contact-history')).to_be_hidden()
            p.locator('#contact-lookup').click();expect(p.locator('#contact-rows article')).to_have_count(2);p.locator('#phone').fill('۰۹۱۲۰۰۰۰۰۰۱');expect(p.locator('#contact-history')).to_be_hidden();expect(p.locator('#contact-rows article')).to_have_count(0)
            for e in fresh:
                now=api('report/summary',{'event':e});assert now['held_people']==prior[e]['held_people'] and now['confirmed_people']==prior[e]['confirmed_people'] and now['finance']==prior[e]['finance']
            check(db+' CRM-01 exact mobile cross-event history respects limited ACL, distinguishes shared number names, explicit form selection without writes',True)
            # CRM-closed lookup: close registration on one disposable event, then
            # prove the independent read-only dossier search still returns its history.
            event_before=next(x for x in api('manage/list',{})['events'] if x['id']==event_a)
            before_profiles=api('registration/contact-profiles',{'event':event_a,'phone':mobile,'after':None})
            before_detail=api('registration/contact-detail',{'event':event_a,'contact':before_profiles['profiles'][0]['id'],'after':None})
            before_finance=api('report/summary',{'event':event_a})['finance']
            before_ticket=api('ticket/retrieve',{'event':event_b,'reservation':history_ids[event_b]})
            closed=api('manage/action',{'id':event_a,'version':event_before['version'],'action':'close'})
            assert closed['version']==event_before['version']+1
            try:
                closed_writes=[]
                def trace_closed_lookup(req):
                    u=urllib.parse.unquote(req.url)
                    if req.method=='POST' and any(x in u for x in ('registration/contact-save','registration/contact-link','registration/contact-begin','registration/contact-resolve','route=hold','/api/hold','route=confirm','/api/confirm')):closed_writes.append(u)
                p.on('request',trace_closed_lookup)
                p.goto(asset('registration.html')+'#event='+event_a)
                expect(p.locator('#event')).to_have_value(event_a);expect(p.locator('#event-state')).to_contain_text('ثبت‌نام بسته')
                expect(p.locator('#hold')).to_be_hidden();expect(p.locator('#contact-independent')).to_be_visible()
                p.locator('#contact-independent-phone').fill('۰۹۱۲۰۰۰۰۰۰۰');p.locator('#contact-independent-phone').press('Enter')
                expect(p.locator('#contact-profile-list').get_by_role('button')).to_have_count(2)
                expect(p.locator('#contact-title')).to_be_focused();expect(p.locator('#contact-title')).to_be_in_viewport()
                p.locator('#contact-profile-list').get_by_role('button',name='نام اول',exact=False).click()
                expect(p.locator('#contact-profile-history')).to_be_visible();expect(p.locator('#contact-profile-history')).to_contain_text('آزمایش محدوده ثبت‌نام 1')
                expect(p.locator('#contact-profile-create')).to_be_hidden();expect(p.locator('#contact-profile-edit')).to_be_hidden()
                expect(p.locator('#contact-profile-history')).not_to_contain_text('خارج از مجوز');expect(p.locator('#contact-profile-history')).not_to_contain_text('شماره نزدیک')
                assert not closed_writes
                if evidence is not None:p.screenshot(path=str(evidence/(db+'-crm-closed-independent-390.png')),animations='disabled')
                check(db+' CRM-01 closed-registration independent contact search returns exact scoped history read-only',True)
                assert api('registration/contact-profiles',{'event':event_a,'phone':mobile,'after':None})==before_profiles
                assert api('registration/contact-detail',{'event':event_a,'contact':before_profiles['profiles'][0]['id'],'after':None})==before_detail
                assert api('report/summary',{'event':event_a})['finance']==before_finance
                assert api('ticket/retrieve',{'event':event_b,'reservation':history_ids[event_b]})==before_ticket
            finally:
                reopened=api('manage/action',{'id':event_a,'version':closed['version'],'action':'open'})
                assert reopened['version']==closed['version']+1
        finally:limited.close()



def independent_browser(ctx,url,db,check,evidence):
    import os
    from playwright.sync_api import expect
    assert os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('SOKNA_DISPOSABLE_DB')=='YES'
    assert db in ('sz_v3_browser_direct','sz_v3_browser_rewrite','sz_ls_browser')
    key=hashlib.sha256(('sokna-events-disposable-ci-v1:recovery:'+os.environ['GITHUB_SHA']).encode()).hexdigest()
    p=ctx.new_page()
    def shot(name):
        for width in (390,1440):
            p.set_viewport_size({'width':width,'height':900})
            check(db+' independent '+name+' RTL no page overflow '+str(width),p.evaluate("document.documentElement.dir==='rtl'&&document.documentElement.scrollWidth<=innerWidth+1"))
            if evidence is not None:p.screenshot(path=str(evidence/(db+'-independent-'+name+'-'+str(width)+'.png')),full_page=True,animations='disabled')
    try:
        p.goto(url+'update.php');expect(p.locator('#advanced-actions')).not_to_have_attribute('open','');expect(p.locator('[name=action]')).to_have_value('status');shot('initial')
        p.locator('[name=recovery_key]').fill(key);p.locator('form button').click();expect(p.locator('#result')).to_be_visible();expect(p.locator('[name=recovery_key]')).to_have_value('');shot('status')
        p.get_by_role('link',name='دریافت پشتیبان برای بازیابی',exact=True).click();expect(p.locator('[name=mode]')).to_have_value('pinned');shot('export')
        p.locator('[name=mode]').select_option('control');p.locator('[name=recovery_key]').fill(key);p.locator('[name=backup_password]').fill('Synthetic independent recovery 1405!');p.locator('form button').click();expect(p.locator('#error')).to_be_visible();expect(p.locator('[name=mode]')).to_have_value('control');expect(p.locator('[name=recovery_key]')).to_have_value('');expect(p.locator('[name=backup_password]')).to_have_value('');shot('unavailable')
        p.locator('[name=mode]').select_option('pinned');p.locator('[name=recovery_key]').fill(key);p.locator('[name=backup_password]').fill('Synthetic independent recovery 1405!')
        with p.expect_download(timeout=60000) as dl:p.locator('form button').click()
        raw=Path(dl.value.path()).read_bytes();check(db+' actual independent pinned encrypted download through browser',raw.startswith(b'SOKNA-SKB1\n') and dl.value.suggested_filename.endswith('.skb'))
    finally:p.close()
