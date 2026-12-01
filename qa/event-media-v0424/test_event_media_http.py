"""Synthetic real HTTP/PDO/GD and private filesystem media acceptance."""
import base64, datetime, json, os, pathlib, re, socket, struct, subprocess, tempfile, time, urllib.request, urllib.error, http.cookiejar, zlib
from zoneinfo import ZoneInfo
R=pathlib.Path(__file__).resolve().parents[1]; checks=[]
def check(n,v):
    checks.append({'name':n,'passed':bool(v)});print(n,bool(v),flush=True);assert v,n
dsn=os.environ.get('SOKNA_PDO_DSN','')
assert os.getenv('SOKNA_DISPOSABLE_DB')=='YES' and re.fullmatch(r'pgsql:host=127\.0\.0\.1;port=[0-9]+;dbname=sokna_events_qa_[a-z0-9_]+',dsn)
def chunk(name,data):return struct.pack('!I',len(data))+name+data+struct.pack('!I',zlib.crc32(name+data)&0xffffffff)
def png(w,h,color=b'\x22\x88\x99'):
    return b'\x89PNG\r\n\x1a\n'+chunk(b'IHDR',struct.pack('!IIBBBBB',w,h,8,2,0,0,0))+chunk(b'tEXt',b'Comment\x00SYNTHETIC_METADATA_MARKER')+chunk(b'IDAT',zlib.compress((b'\x00'+color*w)*h))+chunk(b'IEND',b'')
def b64(v):return base64.b64encode(v).decode()
try:
    subprocess.run(['php',str(R/'qa/seed.php')],check=True)
    with tempfile.TemporaryDirectory() as td:
        d=pathlib.Path(td);sd=d/'sessions';sd.mkdir(mode=0o700);media=d/'media';media.mkdir(mode=0o700);p=d/'config.json'
        with socket.socket() as sock:sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
        origin=f'http://127.0.0.1:{port}';conf=dict(mode='disposable-http-pdo',origin=origin,dsn=dsn,db_user='events_runtime',db_password='disposable-runtime-only',ticket_key=b64(os.urandom(32)),key_version='media-v1',dummy_hash=subprocess.check_output(['php','-r','echo password_hash(bin2hex(random_bytes(32)),PASSWORD_ARGON2ID);'],text=True),session_dir=str(sd),media_dir=str(media))
        def configure(c):
            temp=d/'new.json';temp.write_text(json.dumps(c));temp.chmod(0o600);temp.replace(p)
        configure(conf)
        env=dict(os.environ,SOKNA_HTTP_PDO_CONFIG=str(p),SOKNA_HTTP_PDO_QA='YES')
        server=subprocess.Popen(['php','-S',f'127.0.0.1:{port}','-t',str(R/'public'),str(R/'public/index.php')],env=env,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
        try:
            def client():return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
            op,other,public=client(),client(),client();csrf=''
            def req(path,b=None,extra=None,who=None,token=None):
                data=None if b is None else json.dumps(b).encode();headers={} if data is None else {'Content-Type':'application/json','Origin':origin,'X-CSRF-Token':csrf if token is None else token};headers.update(extra or {})
                q=urllib.request.Request(origin+path,data=data,headers=headers)
                try:r=(who or op).open(q,timeout=15)
                except urllib.error.HTTPError as ex:r=ex
                with r:
                    raw=r.read();return r.status,json.loads(raw) if r.headers.get('Content-Type','').startswith('application/json') else raw,r.headers
            for _ in range(60):
                try:code,b,h=req('/api/session');break
                except OSError:time.sleep(.1)
            check('actual 011 bootstrap ready',code==200 and b['authenticated'] is False);csrf=b['csrf']
            check('anonymous public media empty',req('/api/public/media',who=public)[:2]==(200,{'images':[]}))
            code,b,h=req('/api/login',{'username':'qa-staff','password':'disposable-staff-only'});check('manager login',code==200 and b['authenticated']);csrf=b['csrf']
            oc=req('/api/session',who=other)[1]['csrf'];code,b,_=req('/api/login',{'username':'qa-other','password':'disposable-other-only'},who=other,token=oc);check('second manager login',code==200 and b['authenticated']);oc=b['csrf']
            event='88888888-8888-4888-8888-888888888888';day=(datetime.datetime.now(ZoneInfo('Asia/Tehran'))+datetime.timedelta(days=2)).date().isoformat()
            draft=dict(id=event,version=0,title='QA media event',venue='QA venue',starts_at=day+'T17:00',ends_at=day+'T19:00',capacity=3,price_irr='100000',slug='qa-media-event',summary='synthetic only')
            check('create draft',req('/api/manage/save',draft)[:2]==(200,{'id':event,'version':1}))
            def listing():return req('/api/media/list',dict(event=event))[1]
            def upload(v,role,body,**kw):return req('/api/media/upload',dict(event=event,version=v,role=role,image=b64(body)),**kw)
            def action(v,a):return req('/api/manage/action',dict(id=event,version=v,action=a))[:2]
            def img(a,who=None):return req('/api/media/image?id='+a,who=who)
            def remove(v,a):return req('/api/media/remove',dict(event=event,version=v,asset=a))[:2]
            check('empty draft scoped media list',listing()=={'version':1,'status':'draft','visibility':'draft','images':[]})
            raw=png(2000,1000);small=png(20,30)
            check('cross-event manager list denied',req('/api/media/list',dict(event=event),who=other,token=oc)[0]==403)
            check('cross-event upload denied no files',upload(1,'cover',small,who=other,token=oc)[0]==403 and not list(media.iterdir()))
            check('wrong CSRF denied no files',upload(1,'cover',small,extra={'X-CSRF-Token':'bad'})[0]==403 and not list(media.iterdir()))
            check('SVG and malformed base64 rejected',upload(1,'cover',b'<svg onload="alert(1)"/>')[0]==400 and req('/api/media/upload',dict(event=event,version=1,role='cover',image='!'))[0]==400 and not list(media.iterdir()))
            check('dimension cap rejects image before decode',upload(1,'cover',png(4097,1))[0]==400 and not list(media.iterdir()))
            check('oversize body rejected',upload(1,'cover',b'x'*4195000)[0]==413 and not list(media.iterdir()))
            check('cover upload real image succeeds',upload(1,'cover',raw)[:2]==(200,{'id':event,'version':2}))
            cover=listing()['images'][0]['id'];path=media/(cover+'.jpg');data=path.read_bytes()
            status,jpeg,headers=img(cover);check('private derivative file and actual JPEG response',status==200 and jpeg==data and data.startswith(b'\xff\xd8') and headers['Content-Type']=='image/jpeg' and 'no-store' in headers['Cache-Control'] and path.stat().st_mode&0o777==0o600)
            size=subprocess.check_output(['php','-r','$i=getimagesize($argv[1]);echo $i[0]."x".$i[1];',str(path)],text=True)
            check('resized and source metadata not retained',size=='1600x800' and b'SYNTHETIC_METADATA_MARKER' not in data and len(data)<=1048576)
            check('draft hidden from anonymous and unrelated manager',img(cover,public)[0]==404 and img(cover,other)[0]==404 and req('/api/public/media',who=public)[1]['images']==[])
            check('stale upload rejected before disk write',upload(1,'gallery',small)[0]==400 and len(list(media.iterdir()))==1)
            check('gallery upload',upload(2,'gallery',small)[:2]==(200,{'id':event,'version':3}))
            gallery=next(x['id'] for x in listing()['images'] if x['role']=='gallery')
            check('cover replacement retains old file',upload(3,'cover',png(30,20))[:2]==(200,{'id':event,'version':4}) and path.read_bytes()==data and img(cover)[0]==404)
            new_cover=next(x['id'] for x in listing()['images'] if x['role']=='cover')
            check('new cover unique',new_cover!=cover and img(new_cover)[0]==200)
            check('schedule does not expose media',action(4,'schedule')==(200,{'id':event,'version':5}) and img(new_cover,public)[0]==404)
            check('publish exposes exact safe projection',action(5,'publish')==(200,{'id':event,'version':6}) and all(set(x)=={'slug','id','role','sort_order'} for x in req('/api/public/media',who=public)[1]['images']) and len(req('/api/public/media',who=public)[1]['images'])==2 and img(new_cover,public)[0]==200)
            check('publication remains independent of registration',next(x for x in req('/api/manage/list',{})[1]['events'] if x['id']==event)['registration_status']=='closed')
            check('gallery removal unlinks but preserves bytes',remove(6,gallery)==(200,{'id':event,'version':7}) and (media/(gallery+'.jpg')).is_file() and img(gallery,public)[0]==404)
            check('traversal rejected',req('/api/media/image?id=..%2Fconfig.json',who=public)[0]==404)
            new_path=media/(new_cover+'.jpg');original=new_path.read_bytes();new_path.write_bytes(b'x'*len(original))
            check('tampered file rejected before serving',img(new_cover,public)[0]==404)
            new_path.write_bytes(original);check('restored bytes served',img(new_cover,public)[:2]==(200,original))
            check('unpublish removes public media immediately',action(7,'unpublish')==(200,{'id':event,'version':8}) and req('/api/public/media',who=public)[1]['images']==[] and img(new_cover,public)[0]==404 and img(new_cover)[0]==200)
            # Old configuration still supports text-only mode; no implicit public storage.
            off=dict(conf);off.pop('media_dir');configure(off)
            check('legacy configuration remains usable with media disabled',req('/api/manage/list',{})[0]==200 and req('/api/media/list',dict(event=event))[0]==503 and req('/api/public/media',who=public)[:2]==(200,{'images':[]}))
            configure(dict(conf,media_dir=str(sd)));check('shared session directory refused',req('/api/session')[0]==503)
            configure(conf);check('valid private root restored',req('/api/media/list',dict(event=event))[0]==200)
        finally:server.terminate();server.wait(timeout=5)
finally:
    (R/'qa/event-media-http-results.json').write_text(json.dumps({'scope':'exact candidate HTTP/PDO/GD and local filesystem on disposable PostgreSQL 001-011, synthetic; not production or browser','checks':checks,'all_pass':len(checks)==31 and all(x['passed'] for x in checks)},indent=2))
    if len(checks)!=31 or not all(x['passed'] for x in checks):raise SystemExit(1)
