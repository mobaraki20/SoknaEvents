"""Disposable localhost HTTP->PHP->PDO only; fake private sink, no SMS."""
import json,os,pathlib,socket,subprocess,tempfile,time,http.client,contextlib
R=pathlib.Path(__file__).resolve().parents[1]; checks=[]; proc=None

def check(n,v):
 checks.append({'name':n,'passed':bool(v)});print(n,bool(v),flush=True);assert v,n

def freeport():
 with socket.socket() as s:s.bind(('127.0.0.1',0));return s.getsockname()[1]

class Client:
 def __init__(self):self.cookies={};self.csrf=''
 def call(self,path,body=None,origin=None,csrf=None,method=None,extra=None,keep=True):
  headers={'Cookie':'; '.join(f'{k}={v}' for k,v in self.cookies.items())}
  if body is not None:headers.update({'Content-Type':'application/json','Origin':base if origin is None else origin,'X-CSRF':self.csrf if csrf is None else csrf})
  headers.update(extra or {});c=http.client.HTTPConnection('127.0.0.1',port,timeout=8)
  try:
   c.request(method or ('GET' if body is None else 'POST'),path,body=None if body is None else json.dumps(body),headers=headers);r=c.getresponse();raw=r.read();hs=r.getheaders();status=r.status
   if keep:
    for k,v in hs:
     if k.lower()=='set-cookie':
      pair=v.split(';',1)[0];name,val=pair.split('=',1)
      if 'max-age=0' in v.lower():self.cookies.pop(name,None)
      else:self.cookies[name]=val
   try:d=json.loads(raw)
   except ValueError:d=None
   return status,d,hs,raw
  finally:c.close()
 def session(self):
  x=self.call('/api/account/session');self.csrf=x[1]['csrf'];return x

try:
 assert os.getenv('SOKNA_DISPOSABLE_DB')=='YES'
 with tempfile.TemporaryDirectory(prefix='sokna-account-fixture-') as td:
  private=pathlib.Path(td);private.chmod(0o700);(private/'key').write_bytes(os.urandom(32));(private/'key').chmod(0o600)
  port=freeport();base=f'http://127.0.0.1:{port}';env=dict(os.environ,SOKNA_ACCOUNT_LAB='YES',SOKNA_ACCOUNT_ORIGIN=base,SOKNA_ACCOUNT_PRIVATE=td)
  with (private/'server.log').open('wb') as log:
   proc=subprocess.Popen(['php','-d','display_errors=0','-S',f'127.0.0.1:{port}','-t',str(R/'public'),str(R/'public/index.php')],env=env,stdout=log,stderr=log)
   try:
    for _ in range(80):
     try:
      with socket.create_connection(('127.0.0.1',port),.1):break
     except OSError:time.sleep(.05)
    a=Client();b=Client();mobile='09000000201';bk='__Host-sokna_account_lab_browser';sk='__Host-sokna_account_lab_session'
    status,d,h,raw=a.session();check('anonymous session with private browser cookie',status==200 and d['authenticated'] is False and len(a.cookies[bk])==64 and a.cookies[bk] not in raw.decode())
    check('browser cookie security attributes',any(k.lower()=='set-cookie' and all(vv.lower() in v.lower() for vv in ['Secure','HttpOnly','SameSite=Strict','path=/']) and 'domain=' not in v.lower() for k,v in h))
    check('session response not cached',any(k.lower()=='cache-control' and v=='no-store' for k,v in h));b.session()
    check('separate browser CSRF',a.csrf!=b.csrf)
    check('cross origin denied',a.call('/api/account/request',{'mobile':mobile},origin='https://invalid.example')[0]==403 and not (private/'sink').exists())
    check('wrong CSRF denied',a.call('/api/account/request',{'mobile':mobile},csrf=b.csrf)[0]==403 and not (private/'sink').exists())
    check('missing cookie denied',Client().call('/api/account/request',{'mobile':mobile},csrf=a.csrf)[0]==403)
    check('wrong content type denied',a.call('/api/account/request',{'mobile':mobile},extra={'Content-Type':'text/plain'})[0]==403)
    check('invalid mobile rejected',a.call('/api/account/request',{'mobile':'bad'})[0]==400 and not (private/'sink').exists())
    check('no unknown fields',a.call('/api/account/request',{'mobile':mobile,'actor':'staff'})[0]==400)
    status,d,h,raw=a.call('/api/account/request',{'mobile':mobile});challenge=d['challenge'];sink=json.loads((private/'sink').read_text());code=sink['code'];check('challenge requested, OTP private',status==200 and challenge!='00000000-0000-4000-8000-000000000000' and sink['phone']=='+989000000201' and code not in raw.decode() and set(d)=={'challenge'})
    check('private sink not downloadable',a.call('/sink')[0]==404 and a.call('/api/session')[0]==404)
    status,d,h,raw=a.call('/api/account/request',{'mobile':mobile});check('cooldown response generic no second dispatch',status==200 and d['challenge']=='00000000-0000-4000-8000-000000000000' and json.loads((private/'sink').read_text())==sink)
    body={'mobile':mobile,'challenge':challenge,'code':code}
    check('wrong browser verification denied',b.call('/api/account/login',body)[0]==400 and sk not in b.cookies)
    check('wrong OTP denied',a.call('/api/account/login',dict(body,code='000000' if code!='000000' else '111111'))[0]==400 and sk not in a.cookies)
    status,d,h,raw=a.call('/api/account/login',body);saved=a.cookies.copy();check('correct code logs in without token in body',status==200 and d=={'authenticated':True} and len(a.cookies[sk])==64 and a.cookies[sk] not in raw.decode())
    check('session cookie security attributes',any(k.lower()=='set-cookie' and v.startswith(sk+'=') and all(vv.lower() in v.lower() for vv in ['Secure','HttpOnly','SameSite=Strict','path=/']) and 'domain=' not in v.lower() for k,v in h))
    check('replay login denied',a.call('/api/account/login',body)[0]==400 and a.cookies[sk]==saved[sk])
    check('reload sees authenticated account',a.session()[1]['authenticated'] is True)
    b.cookies[sk]=saved[sk];check('copied session alone cannot authenticate',b.session()[1]['authenticated'] is False)
    check('authenticated account list empty',a.call('/api/account/tickets',{'after':None})[:2]==(200,{'rows':[],'next':None}))
    check('copied token alone cannot read list',b.call('/api/account/tickets',{'after':None})[0]==403)
    check('unknown cursor returns same denial',a.call('/api/account/tickets',{'after':'a1000000-0000-4000-8000-000000000099'})[0]==403)
    check('foreign existing cursor denied',a.call('/api/account/tickets',{'after':'a1000000-0000-4000-8000-000000000004'})[0]==403)
    check('client cannot nominate owner',a.call('/api/account/tickets',{'after':None,'account':'a1000000-0000-4000-8000-000000000001'})[0]==400)
    check('invalid cursor rejected',a.call('/api/account/tickets',{'after':'invalid'})[0]==400)
    check('ticket list CSRF required',a.call('/api/account/tickets',{'after':None},csrf='bad')[0]==403)
    check('ticket list cross origin rejected',a.call('/api/account/tickets',{'after':None},origin='https://invalid.example')[0]==403)
    check('logout requires CSRF',a.call('/api/account/logout',{},csrf='bad')[0]==403 and a.session()[1]['authenticated'] is True)
    status,d,h,raw=a.call('/api/account/logout',{});deleted={v.split('=',1)[0] for k,v in h if k.lower()=='set-cookie' and 'max-age=0' in v.lower()};check('logout revokes and expires both cookies',status==200 and d=={'authenticated':False} and {sk,bk}<=deleted and sk not in a.cookies and bk not in a.cookies)
    a.cookies=saved;check('old cookies cannot restore revoked session',a.session()[1]['authenticated'] is False)
    check('revoked token cannot read list',a.call('/api/account/tickets',{'after':None})[0]==403)
    check('wrong host denied',a.call('/api/account/session',extra={'Host':'invalid.example'})[0]==404)
    check('GET ticket access denied',a.call('/api/account/tickets')[0]==405)
   finally:
    proc.terminate();proc.wait(timeout=10);proc=None
finally:
 if proc is not None:proc.kill();proc.wait()
 (R/'qa/my-tickets-http-results.json').write_text(json.dumps({'scope':'exact lab loopback HTTP with real PDO, manual cookie jar, fake private sink only; no native browser cookie acceptance or external send','checks':checks,'all_pass':bool(checks) and all(x['passed'] for x in checks)},indent=2))
