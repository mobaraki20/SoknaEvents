#!/usr/bin/env python3
"""Local synthetic TLS/HTTP boundary test. No DB, real SMS or production routes."""
import http.client,http.server,json,os,secrets,socket,ssl,subprocess,tempfile,threading,time
from pathlib import Path
import requests
here=Path(__file__).resolve().parent

def check(n,v):
 if not v:raise AssertionError(n)
 print('PASS',n,flush=True)

def port():
 with socket.socket() as s:s.bind(('127.0.0.1',0));return s.getsockname()[1]

with tempfile.TemporaryDirectory(prefix='sokna-http-') as tmp:
 root=Path(tmp);root.chmod(0o700)
 for name in ['root','sub']:
  d=root/name;d.mkdir(mode=0o700)
  for n in ['otp','sessions']:(d/n).mkdir(mode=0o700)
  (d/'key').write_bytes(secrets.token_bytes(32));(d/'key').chmod(0o600)
  subprocess.run(['php','-r','require $argv[1]; (new \\SoknaEvents\\OtpLab\\FileOtpStore($argv[2]))->initialize();',str(here/'FileOtpStore.php'),str(d/'otp')],check=True)
 cert=root/'cert.pem';key=root/'tls.key'
 subprocess.run(['openssl','req','-x509','-newkey','rsa:2048','-nodes','-days','1','-subj','/CN=localhost','-addext','subjectAltName=DNS:localhost','-keyout',str(key),'-out',str(cert)],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,check=True)
 backend=port()
 class Proxy(http.server.BaseHTTPRequestHandler):
  def log_message(self,*a):pass
  def forward(self):
   conn=http.client.HTTPConnection('127.0.0.1',backend,timeout=10)
   headers={k:v for k,v in self.headers.items() if k.lower() not in ['connection','transfer-encoding']}
   body=self.rfile.read(int(self.headers.get('Content-Length','0')))
   conn.request(self.command,self.path,body=body,headers=headers)
   r=conn.getresponse();data=r.read();self.send_response(r.status)
   for k,v in r.getheaders():
    if k.lower() not in ['connection','transfer-encoding','content-length','date','server']:self.send_header(k,v)
   self.send_header('Content-Length',str(len(data)));self.end_headers();self.wfile.write(data);conn.close()
  do_GET=forward;do_POST=forward
 server=http.server.ThreadingHTTPServer(('127.0.0.1',0),Proxy);origin=f'https://localhost:{server.server_port}'
 tls=ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER);tls.load_cert_chain(cert,key);server.socket=tls.wrap_socket(server.socket,server_side=True)
 env=os.environ|{'SOKNA_LOCAL_QA':'YES','SOKNA_QA_ROOT':str(root),'SOKNA_QA_ORIGIN':origin}
 with (root/'php.log').open('w+') as log:
  php=subprocess.Popen(['php','-d','display_errors=0','-S',f'127.0.0.1:{backend}',str(here/'qa-customer-router.php')],env=env,stdout=log,stderr=log)
  thread=threading.Thread(target=server.serve_forever,daemon=True);thread.start()
  try:
   for _ in range(100):
    try:
     with socket.create_connection(('127.0.0.1',backend),timeout=.1):break
    except OSError:time.sleep(.02)
   def client():
    s=requests.Session();s.trust_env=False;s.verify=str(cert);return s
   s=client();other=client();base=origin+'/api/customer/'
   def post(s,op,b,csrf,origin_header=origin,prefix=''):
    return s.post(origin+prefix+'/api/customer/'+op,json=b,headers={'Origin':origin_header,'X-CSRF-Token':csrf},timeout=10)
   a=s.get(base+'session',timeout=10);initial=a.json();cookie=a.headers['Set-Cookie'];name=next(iter(s.cookies.keys()));old=s.cookies.get(name)
   check('actual HTTPS secure HttpOnly SameSite strict customer cookie',a.ok and name.startswith('__Host-sokna-customer-') and all(x in cookie.lower() for x in ['secure','httponly','samesite=strict','path=/']) and 'domain=' not in cookie.lower())
   check('anonymous session has independent csrf',not initial['authenticated'] and len(initial['csrf'])==64)
   csrf=initial['csrf'];phone={'mobile':'09120000000'}
   check('foreign Origin rejected before issuing challenge',post(s,'request',phone,csrf,'https://foreign.invalid').status_code==403 and not (root/'root/sink').exists())
   check('wrong CSRF rejected',post(s,'request',phone,'0'*64).status_code==403)
   check('wrong content type rejected',s.post(base+'request',data='x',headers={'Origin':origin,'X-CSRF-Token':csrf}).status_code==415)
   b={'event':'00000000-0000-4000-8000-000000000001','type':'00000000-0000-4000-8000-000000000002','first':'Guest','last':'QA','quantity':2,'key':secrets.token_hex(16),'event_version':1,'expected_amount_irr':'250000','code':None}
   quote={k:b[k] for k in ['event','type','quantity','code']}
   check('anonymous quote rejected',post(s,'quote',quote,csrf).status_code==401)
   check('anonymous HTTP hold rejected',post(s,'hold',b,csrf).status_code==401 and not (root/'root/hold').exists())
   req=post(s,'request',phone,csrf);check('HTTP challenge response exposes pending only',req.status_code==202 and req.json()=={'pending':True})
   code=json.loads((root/'root/sink').read_text())['code'];o=other.get(base+'session').json()
   check('other browser cannot verify code alone',post(other,'verify',{'code':code},o['csrf']).status_code==403)
   check('pending code does not authorize HTTP hold',post(s,'hold',b,csrf).status_code==401)
   verified=post(s,'verify',{'code':code},csrf);v=verified.json();check('real PHP session ID rotates after successful OTP',verified.ok and v['authenticated'] and v['csrf']!=csrf and s.cookies.get(name)!=old)
   check('verified status does not expose complete mobile','+989120000000' not in verified.text)
   oldclient=client();oldclient.cookies.set(name,old,domain='localhost.local',path='/',secure=True)
   check('old cookie cannot resume authenticated session',not oldclient.get(base+'session').json()['authenticated'])
   csrf=v['csrf'];check('verified quote delegates only validated selection',post(s,'quote',quote,csrf).json()=={'amount_irr':'250000','event_version':1} and post(s,'quote',quote|{'amount_irr':'1'},csrf).status_code==400)
   check('client-supplied phone refused before callback',post(s,'hold',b|{'phone':'09120000001'},csrf).status_code==400 and not (root/'root/hold').exists())
   held=post(s,'hold',b,csrf);record=json.loads((root/'root/hold').read_text());check('HTTP hold callback receives canonical verified phone and consent',held.ok and record=={'phone':'+989120000000','body':b})
   rid=held.json()['reservation_id'];check('HTTP status callback requires key and verified session',post(s,'status',{'reservation':rid,'key':b['key']},csrf).ok and post(s,'status',{'reservation':rid,'key':'0'*32},csrf).status_code==404)
   sub=s.get(origin+'/events-test/api/customer/session');subcookie=sub.headers['Set-Cookie'];check('subfolder uses distinct secure customer cookie and independent session',not sub.json()['authenticated'] and '__Secure-sokna-customer-' in subcookie and 'path=/events-test/' in subcookie.lower())
   check('root authentication does not authorize subfolder hold',post(s,'hold',b,sub.json()['csrf'],prefix='/events-test').status_code==401)
   old=s.cookies.get(name);out=post(s,'logout',{},csrf);check('real logout rotates ID and clears verified identity',out.ok and not out.json()['authenticated'] and s.cookies.get(name)!=old)
   check('old csrf denied after logout',post(s,'hold',b,csrf).status_code==403)
   check('logged out session cannot hold',post(s,'hold',b,out.json()['csrf']).status_code==401)
   print('LOCAL_CUSTOMER_HTTP_QA_PASS',flush=True)
  finally:
   server.shutdown();server.server_close();php.terminate();php.wait(timeout=5);thread.join(timeout=5)
