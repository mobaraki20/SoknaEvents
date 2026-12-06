"""Additional v3 assertions for the existing installer acceptance harness.
No external providers, production credentials, or replacement factory.
"""
import hashlib,json,re,urllib.parse,zipfile,io
from pathlib import Path

def exercise(package,inventory,claim,modes,request,fields,tablecount,root,check):
    p=Path(package);inv=json.loads(Path(inventory).read_text());h=lambda b:hashlib.sha256(b).hexdigest()
    assert h(p.read_bytes())==inv['package_sha256']
    with zipfile.ZipFile(p) as z:
        files={n:z.read(n) for n in z.namelist()};assert z.testzip() is None
    guard=b'<?php http_response_code(404); exit; __halt_compiler();\n'
    manifest=json.loads(files['setup-package/manifest.php'][len(guard):]);assert manifest['format']=='sokna-setup-zip-v3'
    assert manifest['claim_sha256']==h(claim.encode()) and all(claim.encode() not in v for v in files.values())
    with zipfile.ZipFile(io.BytesIO(files['setup-package/payload.php'][len(guard):])) as z:
        check('v3 code-only payload has no distributed install authority or routing marker',not {'private/install-token.json','private/first-use-claim.json','private/routing-mode.json'}.intersection(z.namelist()))
    for host,prefix,web,db,mode in modes:
        initial=prefix+('/setup.php?direct=initial' if mode=='direct' else '/setup-check/api/preflight');prepared=prefix+('/setup.php?direct=prepared' if mode=='direct' else '/api/setup-preflight')
        api=lambda route:prefix+('/api.php?route='+urllib.parse.quote(route,safe='') if mode=='direct' else '/api/'+route)
        asset=lambda name:prefix+('/asset.php?name='+name if mode=='direct' else '/'+name)
        ajax={'Accept':'application/json'}
        st,raw,_=request(host,prefix+'/setup.php',extra=ajax);check(db+' anonymous first use denied before writes',st==400 and json.loads(raw)['code']=='first_use_required' and not root(web).exists() and tablecount(db)==0)
        st,raw,headers=request(host,prefix+'/setup.php',{'mode':'claim','claim':claim},extra=ajax);assert st==200 and json.loads(raw)['ok'];cookie=headers['Set-Cookie'].split(';')[0];auth=ajax|{'Cookie':cookie}
        st,raw,_=request(host,prefix+'/setup.php',extra={'Cookie':cookie});check(db+' no manual install token or file input in wizard',st==200 and b'id="wizard"' in raw and b'name="token"' not in raw and b'id="install-key-file"' not in raw)
        st,raw,_=request(host,initial,{'mode':'proof'},extra=auth);assert st==200,(db,st,raw);proof=json.loads(raw)['proof'];assert proof.startswith(mode+'.')
        data=fields(db);data.pop('token',None);data['routing_proof']=proof
        st,raw,_=request(host,initial,{k:v for k,v in (data|{'mode':'test'}).items() if k not in ('brand','admin_user','admin_password')},extra=auth);check(db+' database preflight without manual token',st==200 and json.loads(raw)['ok'] and tablecount(db)==0)
        st,raw,_=request(host,initial,data|{'mode':'prepare'},extra=auth);assert st==200,(db,st,raw);check(db+' staged code private root no DDL',json.loads(raw)['ok'] and tablecount(db)==0 and root(web).exists())
        for path in [prefix+'/bootstrap.php',prefix+'/private-location.php',prefix+'/private/config.json',prefix+'/setup-package/payload.php']:
            check(db+' protected '+path,request(host,path)[0] in (403,404))
        check(db+' real prepared UI and unavailable API',request(host,asset('events.html'))[0]==200 and request(host,api('session'))[0]==503)
        st,raw,_=request(host,prepared,{'mode':'proof'},extra=auth);assert st==200,(db,st,raw);data['root_proof']=json.loads(raw)['proof']
        st,raw,_=request(host,prepared,data,extra=auth);assert st==200,(db,st,raw);check(db+' actual install 31 tables and no residual install token',json.loads(raw)['installed'] and tablecount(db)==31 and not (root(web)/'install-token.json').exists())
        st,raw,headers=request(host,api('session'));assert st==200;session=json.loads(raw);sess=headers['Set-Cookie'].split(';')[0]
        st,raw,headers=request(host,api('login'),extra={'Cookie':sess,'X-CSRF-Token':session['csrf']},jsonbody={'username':data['admin_user'],'password':data['admin_password']});check(db+' manager login via actual selected transport',st==200 and json.loads(raw)['authenticated'])
        st,raw,_=request(host,api('release'));check(db+' active version matches signed v3 payload',st==200 and json.loads(raw)['product_version']==inv['product_version'])
        check(db+' selected transport persisted and wizard cleaned',not (web/'setup.php').exists() and ((root(web)/'routing-mode.json').exists()==(mode=='direct')) and request(host,prefix+'/install.php')[0]==409)
        check(db+' provider activation remains blocked',request(host,api('customer/session'))[0]==404)
    check('v3 exact archive unchanged',h(p.read_bytes())==inv['package_sha256'])
    return {'package_sha256':inv['package_sha256'],'source_commit':inv['source_commit'],'destinations':[m[3] for m in modes],'production_authorized':False}

def browser_exercise(port,claim,fields,modes,check):
    import os
    from playwright.sync_api import sync_playwright,expect
    with sync_playwright() as p:
        opts={'args':['--no-sandbox','--no-proxy-server','--host-resolver-rules=MAP *.qa.invalid 127.0.0.1, EXCLUDE localhost'],'headless':True}
        if os.getenv('SOKNA_CHROMIUM'):opts['executable_path']=os.environ['SOKNA_CHROMIUM']
        browser=p.chromium.launch(**opts)
        try:
            for host,prefix,db,mode,width in modes:
                ctx=browser.new_context(ignore_https_errors=True,viewport={'width':width,'height':900});page=ctx.new_page();page.set_default_timeout(25000);errors=[];page.on('pageerror',lambda e:errors.append(str(e)))
                url=f'https://{host}:{port}{prefix}/setup.php';page.goto(url+'#claim='+claim,wait_until='domcontentloaded');expect(page.locator('body')).to_have_attribute('data-ready','1');assert not page.url.endswith(claim)
                page.locator('#next').click();page.locator('#next').click();expect(page.locator('#route-status')).to_have_text(('PHP مستقیم' if mode=='direct' else 'Rewrite')+'؛ مسیریابی و حفاظت تأیید شد');page.locator('#next').click();expect(page.locator('[data-step="3"]')).to_be_visible()
                check(db+' browser automatic routing and no extra file/key input',page.locator('[name=token],#install-key-file').count()==0)
                cfg=fields(db)
                for name in ['db_host','db_port','db_name','db_user','db_password']:page.locator(f'[name="{name}"]').fill(cfg[name])
                page.locator('#db-test').click();expect(page.locator('#db-result')).to_have_class(re.compile(r'\bsuccess\b'));page.locator('#next').click()
                for name in ['brand','admin_user','admin_password']:page.locator(f'[name="{name}"]').fill(cfg[name])
                page.locator('#next').click();page.locator('#install-submit').click();expect(page.locator('#enter')).to_be_visible(timeout=60000);page.locator('#enter').click();expect(page.locator('#login')).to_be_visible();page.locator('#username').fill(cfg['admin_user']);page.locator('#password').fill(cfg['admin_password']);page.locator('#login button').click();expect(page.locator('body')).to_have_class(re.compile(r'\bproduct-auth\b'))
                check(db+' browser actual login after automatic selection',not errors and page.locator('body').is_visible());ctx.close()
        finally:browser.close()
