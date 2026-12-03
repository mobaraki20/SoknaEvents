"""Loopback PHP HTTP contract. --local checks guards without a database; CI checks actual PDO."""
import http.client,json,os,pathlib,socket,subprocess,sys,tempfile,time
root=pathlib.Path(__file__).resolve().parents[1]
local='--local' in sys.argv
checks=[]
def check(name,condition):
    checks.append({'name':name,'passed':bool(condition)})
    print(name,bool(condition),flush=True)
    assert condition,name
with socket.socket() as sock:
    sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
base=f'http://127.0.0.1:{port}'
if not local: assert os.environ.get('SOKNA_DISPOSABLE_DB')=='YES'
env=dict(os.environ,SOKNA_CATALOG_LAB='YES',SOKNA_CATALOG_ORIGIN=base,SOKNA_DISPOSABLE_DB='YES')
if local: env['SOKNA_PDO_DSN']='pgsql:host=127.0.0.1;port=1;dbname=sokna_events_qa_local'
def call(path,method='GET',headers=None,body=None):
    c=http.client.HTTPConnection('127.0.0.1',port,timeout=8)
    try:
        c.request(method,path,body=body,headers=headers or {})
        r=c.getresponse();data=r.read();h={k.lower():v for k,v in r.getheaders()}
        return r.status,json.loads(data) if data else None,h
    finally:c.close()
try:
    with tempfile.TemporaryFile() as log:
        p=subprocess.Popen(['php','-d','display_errors=0','-S',f'127.0.0.1:{port}','-t',str(root/'public'),str(root/'public/catalog_http.php')],env=env,stdout=log,stderr=log)
        try:
            for i in range(80):
                try:
                    with socket.create_connection(('127.0.0.1',port),.1):break
                except OSError:time.sleep(.05)
            else:raise RuntimeError('server not ready')
            path='/api/public/catalog/qa-open'
            for name,url in [('unknown route','/api/account/session'),('raw PHP hidden','/catalog_http.php'),('encoded path','/api/public/catalog/qa%2Dopen'),('extra path','/api/public/catalog/qa-open/extra'),('query rejected',path+'?quantity=2'),('invalid slug','/api/public/catalog/QA'),('overlong slug','/api/public/catalog/'+('a'*81))]:
                status,d,h=call(url);check(name,status==404 and d=={'error':'unavailable'})
            status,d,h=call(path,'POST',body='{}');check('POST denied',status==405 and h.get('allow')=='GET')
            status,d,h=call(path,'DELETE');check('DELETE denied',status==405)
            status,d,h=call(path,headers={'Host':'invalid.example'});check('wrong host denied',status==404)
            status,d,h=call(path,body='{}');check('GET body denied',status==400)
            status,d,h=call('/api/public/catalog/QA');check('error no-store and JSON',h.get('cache-control')=='no-store' and h.get('content-type','').startswith('application/json') and h.get('x-content-type-options')=='nosniff')
            if local:
                status,d,h=call(path);check('unavailable database fails closed',status==503 and d=={'error':'unavailable'})
            else:
                status,d,h=call(path);check('real PDO public event',status==200 and d['title']=='رویداد آزمایشی' and d['summary']=='معرفی آزمایشی')
                check('exact public field allowlist',set(d)=={'id','slug','title','venue','starts_at','ends_at','summary','group_min','group_percent','gift_paid','gift_free','registration_state','types'})
                check('active types only, exact amounts',[x['price_irr'] for x in d['types']]==['0','100000','999999999999'] and all(set(x)=={'id','name','price_irr'} for x in d['types']))
                check('offer terms and open window',d['registration_state']=='open' and [d[x] for x in ['group_min','group_percent','gift_paid','gift_free']]==[2,10,3,1])
                check('success no-store no cookie',h.get('cache-control')=='no-store' and 'set-cookie' not in h and h.get('referrer-policy')=='no-referrer')
                check('repeat identical',call(path)[1]==d)
                for slug in ['qa-private','qa-draft','unknown']:
                    status,body,_=call('/api/public/catalog/'+slug);check(slug+' hidden',status==404 and body=={'error':'unavailable'})
                for state in ['closed','paused']:
                    status,body,_=call('/api/public/catalog/qa-'+state);check(state+' window visible but not open',status==200 and body['registration_state']==state)
                check('no checkout route',call('/api/public/hold','POST',body='{}')[0]==404)
        finally:
            p.terminate()
            try:p.wait(timeout=5)
            except subprocess.TimeoutExpired:p.kill();p.wait()
finally:
    expected=13 if local else 24
    result={'scope':'local loopback HTTP guards only; no DB' if local else 'disposable loopback HTTP to PHP to PostgreSQL; anonymous read-only catalog only','checks':checks,'all_pass':len(checks)==expected and all(x['passed'] for x in checks)}
    (root/'qa'/('catalog-http-local-results.json' if local else 'catalog-http-pdo-results.json')).write_text(json.dumps(result,indent=2)+'\n')
    if not result['all_pass']:raise RuntimeError('incomplete catalog HTTP qualification')
