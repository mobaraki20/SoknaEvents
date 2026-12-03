"""Real loopback HTTP through the cumulative Web and CatalogLab to PostgreSQL.
Run after the existing disposable catalog seed. No checkout or production services.
"""
import http.client,json,os,pathlib,socket,subprocess,tempfile,time
R=pathlib.Path(__file__).resolve().parent
assert os.environ.get('SOKNA_DISPOSABLE_DB')=='YES'
checks=[]
def check(name,passed):
 checks.append({'name':name,'passed':bool(passed)});print(name,bool(passed),flush=True);assert passed,name
try:
 with tempfile.TemporaryDirectory() as d:
  with socket.socket() as sock:sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
  origin=f'http://127.0.0.1:{port}';env=dict(os.environ,SOKNA_HTTP_QA='YES',QA_ORIGIN=origin,QA_DIR=d,QA_HASH=subprocess.check_output(['php','-r','echo password_hash("fixture-only",PASSWORD_ARGON2ID);'],text=True))
  with tempfile.TemporaryFile() as log:
   p=subprocess.Popen(['php','-d','display_errors=0','-S',f'127.0.0.1:{port}',str(R/'catalog_web_pdo_fixture.php')],env=env,stdout=log,stderr=log)
   def req(path,method='GET',body=None,headers=None):
    c=http.client.HTTPConnection('127.0.0.1',port,timeout=8)
    try:
     c.request(method,path,body=body,headers=headers or {});r=c.getresponse();return r.status,json.loads(r.read()),{k.lower():v for k,v in r.getheaders()}
    finally:c.close()
   try:
    for _ in range(80):
     try:
      with socket.create_connection(('127.0.0.1',port),.1):break
     except OSError:time.sleep(.05)
    else:raise RuntimeError('server not ready')
    prefix='/api/public/catalog/';path=prefix+'qa-open';status,detail,h=req(path)
    check('real cumulative Web PDO detail',status==200 and detail['title']=='رویداد آزمایشی' and detail['summary']=='معرفی آزمایشی')
    check('exact public field allowlist',set(detail)=={'id','slug','title','venue','starts_at','ends_at','summary','group_min','group_percent','gift_paid','gift_free','registration_state','types'})
    check('active tariff exact amounts',[x['price_irr'] for x in detail['types']]==['0','100000','999999999999'] and all(set(x)=={'id','name','price_irr'} for x in detail['types']))
    check('offer terms and open state',detail['registration_state']=='open' and [detail[x] for x in ['group_min','group_percent','gift_paid','gift_free']]==[2,10,3,1])
    check('no cookie or session','set-cookie' not in h and not list(pathlib.Path(d).glob('sess_*')))
    check('security headers','no-store' in h['cache-control'] and h['referrer-policy']=='no-referrer' and h['x-content-type-options']=='nosniff' and 'application/json' in h['content-type'])
    check('repeat identical',req(path)[1]==detail)
    for slug in ['qa-private','qa-draft','unknown']:
     check(slug+' hidden',req(prefix+slug)[:2]==(404,{'error':'unavailable'}))
    for state in ['closed','paused']:
     a,b,_=req(prefix+'qa-'+state);check(state+' visible not open',a==200 and b['registration_state']==state)
    for name,url in [('query rejected',path+'?quantity=2'),('encoded slug',prefix+'qa%2Dopen'),('invalid slug',prefix+'QA'),('extra path',path+'/extra'),('too long',prefix+'a'*81),('missing slug','/api/public/catalog')]:
     check(name,req(url)[:2]==(404,{'error':'unavailable'}))
    check('wrong host denied',req(path,headers={'Host':'invalid.example'})[:2]==(404,{'error':'unavailable'}))
    a,b,h=req(path,'POST',body='{}');check('POST denied',a==405 and h['allow']=='GET')
    check('DELETE denied',req(path,'DELETE')[0]==405)
    check('GET body denied',req(path,body='{}')[0]==400)
    pathlib.Path(d,'catalog-off').touch();a,b,h=req(path);check('disabled fails closed without session',a==503 and b=={'error':'unavailable'} and 'set-cookie' not in h);pathlib.Path(d,'catalog-off').unlink()
    check('no session created by any catalog request',not list(pathlib.Path(d).glob('sess_*')))
    a,b,_=req('/api/public/events');check('existing list uses real staff projection',a==200 and 'qa-open' in [x['slug'] for x in b['events']] and 'qa-private' not in [x['slug'] for x in b['events']])
    a,b,h=req('/api/session');check('existing staff session unaffected',a==200 and b['authenticated'] is False and 'set-cookie' in h)
    cookie=h['set-cookie'].split(';')[0];check('anonymous staff write denied',req('/api/hold','POST',body='{}',headers={'Cookie':cookie,'Origin':origin,'X-CSRF-Token':b['csrf'],'Content-Type':'application/json'})[0]==401)
    check('anonymous public hold disabled',req('/api/public/hold','POST',body='{}',headers={'Cookie':cookie,'Origin':origin,'X-CSRF-Token':b['csrf'],'Content-Type':'application/json'})[0]==401)
   finally:p.terminate();p.wait(timeout=5)
finally:
 result={'scope':'real cumulative Web HTTP -> dedicated CatalogLab PDO role, disposable database and historical fixture; no production Bootstrap or browser networking','checks':checks,'all_pass':len(checks)==28 and all(x['passed'] for x in checks)}
 (R/'catalog-web-pdo-results.json').write_text(json.dumps(result,indent=2)+'\n')
 if not result['all_pass']:raise RuntimeError('qualification incomplete: '+str(len(checks)))
