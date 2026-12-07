"""Routine update in actual installed Chromium; disposable, signed fixture only.
This extends the existing extracted ZIP acceptance; it is not an alternate factory.
"""
import hashlib,io,json,os,re,subprocess,tempfile,urllib.parse,zipfile
from pathlib import Path
from playwright.sync_api import expect


def fixture_updates(package):
    assert os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('SOKNA_DISPOSABLE_DB')=='YES'
    commit=os.environ['GITHUB_SHA'];assert re.fullmatch('[a-f0-9]{40}',commit)
    with zipfile.ZipFile(package) as outer:
        raw=outer.read('setup-package/payload.php');guard=b'<?php http_response_code(404); exit; __halt_compiler();\n';assert raw.startswith(guard)
    with zipfile.ZipFile(io.BytesIO(raw[len(guard):])) as inner:
        m=json.loads(inner.read('MANIFEST.json'));assert m['source_commit']==commit and m['factory_profile']=='disposable-ci-v1' and m['control_profile']=='versioned-v2'
        files={n[8:]:inner.read(n) for n in m['files'] if any(n.startswith('private/'+k+'/') for k in ('core','ui','engine'))}
    source=m['product_version'];parts=source.split('.');target='.'.join(parts[:2]+[str(int(parts[2])+1)])
    old=("PRODUCT_VERSION='"+source+"'").encode();new=("PRODUCT_VERSION='"+target+"'").encode();assert files['core/Installer.php'].count(old)==1
    files['core/Installer.php']=files['core/Installer.php'].replace(old,new)
    seed=hashlib.sha256(('sokna-zip-disposable-fixture-v1:'+commit).encode()).digest()
    # DER Ed25519 PKCS#8 built only from the public deterministic test seed.
    key=bytes.fromhex('302e020100300506032b657004220420')+seed
    def make(fr,to,seq,payload):
        def cat(k):return {n[len(k)+1:]:{'bytes':len(v),'sha256':hashlib.sha256(v).hexdigest()} for n,v in payload.items() if n.startswith(k+'/')}
        manifest={'format':'sokna-events-code-update-v1','product':'sokna-events','from':fr,'release':to,'sequence':seq,'schema':hashlib.sha256(payload['core/schema.sql']).hexdigest(),'mode':'code-only','product_version':target,'build_id':commit,'files':cat('core'),'components':{'ui':cat('ui'),'engine':cat('engine')}}
        data=json.dumps(manifest,separators=(',',':')).encode()
        with tempfile.TemporaryDirectory(prefix='routine-browser-qa-') as name:
            d=Path(name);(d/'key.der').write_bytes(key);(d/'key.der').chmod(0o600);(d/'manifest').write_bytes(data)
            sig=subprocess.check_output(['openssl','pkeyutl','-sign','-rawin','-inkey',str(d/'key.der'),'-keyform','DER','-in',str(d/'manifest')]);assert len(sig)==64
        buf=io.BytesIO()
        with zipfile.ZipFile(buf,'w',compression=zipfile.ZIP_STORED) as out:
            for n,v in {'manifest.json':data,'manifest.sig':sig,**payload}.items():
                i=zipfile.ZipInfo(n);i.create_system=3;i.external_attr=0o100600<<16;out.writestr(i,v)
        return {'name':'disposable-routine.zip','mimeType':'application/zip','buffer':buf.getvalue()}
    good=make('baseline','qa-routine-browser',1,files)
    broken=files.copy();ctl=broken['engine/Control.php'];assert ctl.count(b'$this->slots->completeProbe')==1
    broken['engine/Control.php']=ctl.replace(b'$this->slots->completeProbe',b'throw new RuntimeException("synthetic browser health failure");$this->slots->completeProbe',1)
    return source,target,good,make('qa-routine-browser','qa-routine-browser-fail',2,broken)


def routine_browser(page,ctx,url,db,check,evidence,cfg,package):
    assert db in ('sz_v3_browser_direct','sz_v3_browser_rewrite','sz_ls_browser') and cfg['db_name']==db
    source,target,good,bad=fixture_updates(package);route_url=url+'routine-update.php';width=page.viewport_size['width'];errors=[]
    page.on('pageerror',lambda e:errors.append(str(e)))
    def shot(p,name):
        p.evaluate('async()=>{await document.fonts.ready;window.scrollTo(0,0)}')
        for w in (390,768,1440):
            p.set_viewport_size({'width':w,'height':900});p.evaluate('async()=>{await new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)))}')
            g=p.evaluate('({dir:document.documentElement.dir,w:innerWidth,scroll:document.documentElement.scrollWidth})')
            check(db+' routine '+name+' RTL viewport '+str(w),g['dir']=='rtl' and g['scroll']<=g['w']+1)
            if evidence is not None:evidence.mkdir(parents=True,exist_ok=True);p.screenshot(path=str(evidence/(db+'-routine-'+name+'-'+str(w)+'.png')),full_page=True,animations='disabled')
        p.set_viewport_size({'width':width,'height':900})
    # Actual fresh setup must already include the signed entrypoint, no first-use webroot mutation.
    p=ctx.new_page();p.on('pageerror',lambda e:errors.append(str(e)))
    r=p.goto(route_url);assert r.status==200
    expect(p.locator('#current')).to_have_text(source);expect(p.locator('#archive')).to_be_enabled();check(db+' fresh installed signed routine gateway ready',True)
    p.goto(url+'asset.php?name=maintenance.html');expect(p.locator('#routine-link')).to_be_visible();p.locator('#routine-link').click();expect(p.locator('#archive')).to_be_enabled();expect(p.locator('label[for=archive]')).to_have_text('انتخاب فایل ZIP');expect(p.locator('#archive-name')).to_have_text('فایلی انتخاب نشده است.');shot(p,'ready')
    check(db+' routine update no emergency credential and one explicit confirmation',p.locator('[name=recovery_key]').count()==0 and p.locator('#start').count()==1)
    # Reject an altered signature before confirmation; no mutation.
    corrupt=io.BytesIO()
    with zipfile.ZipFile(io.BytesIO(good['buffer'])) as z,zipfile.ZipFile(corrupt,'w') as o:
        for i in z.infolist():
            b=z.read(i.filename);o.writestr(i,bytes([b[0]^1])+b[1:] if i.filename=='manifest.sig' else b)
    p.locator('#archive').set_input_files({'name':'damaged.zip','mimeType':'application/zip','buffer':corrupt.getvalue()});expect(p.locator('#error')).to_be_visible();expect(p.locator('#confirmation')).to_be_hidden();shot(p,'invalid')
    p.locator('#archive').set_input_files(good);expect(p.locator('#start')).to_be_enabled();expect(p.locator('#target')).to_have_text(target);expect(p.locator('#current')).to_have_text(source);expect(p.locator('#archive-name')).to_have_text(good['name']);expect(p.locator('#refresh')).to_be_disabled();shot(p,'confirmed-package')
    # Commit prepare exactly once on the real server, then deliberately lose its response.
    # A probe is temporarily prevented from reaching the server until a new browser session.
    prepared=[];attempts=[]
    def fault(r):
        req=r.request;body=req.post_data_buffer or b''
        if req.method=='POST' and b'name="action"' in body and re.search(rb'name="action"\r?\n\r?\nnext\r?\n',body):
            phase='probing' if re.search(rb'name="phase"\r?\n\r?\nprobing\r?\n',body) else 'staged';attempts.append(phase)
            if phase=='staged':
                assert not prepared,'prepare replayed after lost response'
                # APIRequestContext does not inherit Chromium's test DNS resolver.
                parsed=urllib.parse.urlsplit(req.url)
                assert parsed.scheme=='https' and (parsed.hostname=='localhost' or parsed.hostname.endswith('.qa.invalid')) and parsed.port
                headers=req.all_headers();headers['host']=parsed.netloc
                destination=urllib.parse.urlunsplit(('https','127.0.0.1:'+str(parsed.port),parsed.path,parsed.query,''))
                res=r.fetch(url=destination,headers=headers,timeout=60000,max_redirects=0)
                assert res.ok and res.json()['routine']['state']=='probing';prepared.append(True)
            r.abort('failed');return
        r.continue_()
    p.route(route_url,fault);p.locator('#start').click();expect(p.locator('#status')).to_contain_text('نقطه بازگشت ثبت شده',timeout=60000);check(db+' actual lost prepare response reconciled from server without duplicate prepare',len(prepared)==1 and attempts.count('staged')==1);expect(p.locator('#error')).to_contain_text('ادامه خودکار متوقف شده است',timeout=30000);expect(p.locator('#status')).to_contain_text('نقطه بازگشت ثبت شده');expect(p.locator('#current-label')).to_have_text('آخرین نسخه فایل‌های تأییدشده');expect(p.locator('#step-health')).to_have_attribute('aria-current','step');shot(p,'paused')
    p.close()
    # Browser closed/lost cookie; fresh context must reauthenticate without emergency key.
    fresh=ctx.browser.new_context(ignore_https_errors=True,viewport={'width':390,'height':900});q=fresh.new_page();q.on('pageerror',lambda e:errors.append(str(e)))
    try:
        q.goto(route_url);expect(q.locator('#reauth')).to_be_visible();expect(q.locator('#login-button')).to_be_enabled();expect(q.locator('#login-user')).to_be_focused();shot(q,'reauth')
        q.locator('#login-user').fill(cfg['admin_user']);q.locator('#login-password').fill(cfg['admin_password']);q.locator('#login-button').click();expect(q.locator('#status')).to_have_text('نسخه جدید فعال شد و بررسی سلامت موفق بود.',timeout=60000);expect(q.locator('#current')).to_have_text(target);check(db+' new real browser session resumes exact paused release after manager login',True);expect(q.locator('#selection')).to_be_hidden();expect(q.locator('#progress')).to_be_hidden();expect(q.locator('#target-wrap')).to_be_hidden();expect(q.locator('#return-app')).to_be_visible();expect(q.locator('#status')).to_be_focused();check(db+' terminal success has one confirmed version and primary return, no unrelated form',True);shot(q,'complete')
        q.reload();expect(q.locator('#status')).to_have_text('نسخه جدید فعال شد و بررسی سلامت موفق بود.');check(db+' successful release status persists after reload',True)
        # Second, correctly signed synthetic package fails health: previous release survives.
        q.locator('#another').click();expect(q.locator('#selection')).to_be_visible();q.locator('#archive').set_input_files(bad);expect(q.locator('#start')).to_be_enabled();q.locator('#start').click();expect(q.locator('#status')).to_contain_text('به‌روزرسانی جدید فعال نشده است.',timeout=60000);expect(q.locator('#current')).to_have_text(target);expect(q.locator('#selection')).to_be_hidden();expect(q.locator('#return-app')).to_be_visible();expect(q.locator('#current-label')).to_have_text('نسخه فعال');shot(q,'rollback')
        q.reload();expect(q.locator('#status')).to_contain_text('به‌روزرسانی جدید فعال نشده است.');check(db+' health failure and rollback persist after reload',True)
        q.locator('#return-app').click();expect(q.locator('#routine-link')).to_be_visible();check(db+' return to authenticated maintenance after rollback',True)
        check(db+' routine browser no JavaScript errors',not errors)
    finally:fresh.close()
