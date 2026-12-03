"""Disposable localhost TLS qualification only. Never resolves or contacts any SMS provider."""
import http.server, ssl, threading, tempfile, subprocess, pathlib, os, json, time
R = pathlib.Path(__file__).resolve().parents[1]
checks=[]; requests=[]
def check(name, passed):
    checks.append(dict(name=name,passed=bool(passed))); print(name, 'PASS' if passed else 'FAIL',flush=True)
def run(*args, **kw): return subprocess.run(args, check=True, stdout=subprocess.PIPE, stderr=subprocess.PIPE, **kw)
class Handler(http.server.BaseHTTPRequestHandler):
    protocol_version='HTTP/1.1'
    def log_message(self,*a): pass
    def do_GET(self): self.respond()
    def do_POST(self): self.respond()
    def respond(self):
        data=self.rfile.read(int(self.headers.get('Content-Length','0')))
        requests.append((self.path,self.command,data,self.headers.get('X-QA')))
        status=200; body=b'{"qa":true}'; extra={}
        if self.path=='/redirect':status=302;extra={'Location':'/must-not-follow'}
        elif self.path=='/oversize':body=b'x'*65537
        elif self.path=='/boundary':body=b'x'*65536
        elif self.path=='/header':extra={'X-QA-Big':'x'*17000}
        elif self.path=='/slow':time.sleep(10)
        try:
            self.send_response(status)
            for k,v in extra.items(): self.send_header(k,v)
            self.send_header('Content-Length',str(len(body)));self.send_header('Content-Type','application/json');self.end_headers();self.wfile.write(body)
        except (BrokenPipeError,ConnectionResetError,ssl.SSLError):pass
with tempfile.TemporaryDirectory() as tmp:
    p=pathlib.Path(tmp)
    # Self-signed lab cert trusted only by the explicit test process. SAN deliberately excludes localhost.
    run('openssl','req','-x509','-newkey','rsa:2048','-sha256','-nodes','-days','1','-subj','/CN=127.0.0.1','-addext','subjectAltName=IP:127.0.0.1','-keyout',str(p/'key.pem'),'-out',str(p/'cert.pem'))
    srv=http.server.ThreadingHTTPServer(('127.0.0.1',0),Handler)
    ctx=ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER);ctx.minimum_version=ssl.TLSVersion.TLSv1_2;ctx.load_cert_chain(p/'cert.pem',p/'key.pem');srv.socket=ctx.wrap_socket(srv.socket,server_side=True)
    threading.Thread(target=srv.serve_forever,daemon=True).start()
    php=p/'run.php';php.write_text('''<?php
require $argv[1].'/src/SmsContract.php';require $argv[1].'/src/SmsHttpLab.php';
if(!extension_loaded('curl'))exit(90);
// Reflection is restricted to QA: exercise the native exchange directly on loopback,
// not by weakening the production-style compiler's fixed provider hosts.
$c=\\SoknaEvents\\SmsLab\\SmsHttpLab::nativeCandidate();$prop=new ReflectionProperty($c,'exchange');$f=$prop->getValue($c);
try{$r=$f(['method'=>$argv[3],'url'=>$argv[2],'headers'=>['Accept: application/json','X-QA: synthetic','Content-Type: application/json'],'body'=>'{"synthetic":true}']);echo json_encode(['ok'=>true,'status'=>$r['http'],'length'=>strlen($r['body'])]);}
catch(Throwable $e){echo json_encode(['ok'=>false,'safe'=>$e->getMessage()==='sms transport result unknown']);}
''')
    def invoke(path,method='GET',trusted=True,host='127.0.0.1',scheme='https'):
        args=['php'];
        if trusted:args+=['-d','curl.cainfo='+str(p/'cert.pem')]
        # Avoid external proxy, environment credentials, provider URLs; only loopback.
        t=time.monotonic();res=run(*args,str(php),str(R),f'{scheme}://{host}:{srv.server_port}{path}',method,timeout=15);d=json.loads(res.stdout);return d,time.monotonic()-t
    try:
        r,_=invoke('/ok');check('native TLS verified GET',r=={'ok':True,'status':200,'length':11})
        r,_=invoke('/post','POST');check('native TLS verified POST exact synthetic payload',r['ok'] and requests[-1]==('/post','POST',b'{"synthetic":true}','synthetic'))
        before=len(requests);r,_=invoke('/redirect');check('native redirect not followed',r['ok'] and r['status']==302 and len(requests)==before+1 and requests[-1][0]=='/redirect')
        before=len(requests);r,_=invoke('/untrusted',trusted=False);check('untrusted certificate refused',not r['ok'] and r.get('safe') and len(requests)==before)
        before=len(requests);r,_=invoke('/wrong-host',host='localhost');check('hostname mismatch refused',not r['ok'] and r.get('safe') and len(requests)==before)
        before=len(requests);r,_=invoke('/plain',scheme='http');check('plain HTTP protocol refused',not r['ok'] and r.get('safe') and len(requests)==before)
        r,_=invoke('/boundary');check('native exact response limit accepted',r['ok'] and r['length']==65536)
        r,_=invoke('/oversize');check('native oversized body abort',not r['ok'] and r.get('safe'))
        r,_=invoke('/header');check('native oversized headers abort',not r['ok'] and r.get('safe'))
        r,t=invoke('/slow');check('native total timeout bounded',not r['ok'] and r.get('safe') and 6.5<=t<=10)
    finally:srv.shutdown();srv.server_close()
result={'scope':'real PHP cURL over synthetic HTTPS loopback only; certificate, host, redirect, sizes and total timeout; not provider connectivity','checks':checks,'all_pass':len(checks)==10 and all(c['passed'] for c in checks)}
(R/'results').mkdir(exist_ok=True);(R/'results'/'sms-tls-results.json').write_text(json.dumps(result,indent=2));print(f"{len(checks)} checks",result['all_pass']);raise SystemExit(0 if result['all_pass'] else 1)
