"""Synthetic-only real PostgreSQL capture/restore exercise; no live data."""
import hashlib, json, os, re, subprocess, sys, tempfile, uuid
from pathlib import Path
import psycopg
from psycopg import sql
from psycopg.conninfo import conninfo_to_dict

qa=Path(__file__).resolve().parents[1]
sys.path[:0]=[str(Path(__file__).resolve().parent),str(qa/'backup-v049/src')]
from consistent_capture import capture, inventory, validate, publish
from backup_lab import decode, encode

DSN=os.environ['SOKNA_TEST_DSN']; C=os.environ['PG_CONTAINER']; SOURCE='sokna_events_qa_ci'; DEST='sokna_events_qa_media_restore'
info=conninfo_to_dict(DSN)
assert os.environ.get('SOKNA_DISPOSABLE_DB')=='YES' and re.fullmatch(r'[0-9a-f]{64}',C)
assert info['host']=='127.0.0.1' and info['dbname']==SOURCE and info['user']=='qa'
checks=[]
def check(name,ok):
    checks.append({'name':name,'passed':bool(ok)});print(name,bool(ok),flush=True)
    if not ok: raise AssertionError(name)
def connect(db=SOURCE): return psycopg.connect(DSN,dbname=db)
def cmd(*args,input=None):
    return subprocess.run(['docker','exec','-i',C,*args],input=input,stdout=subprocess.PIPE,stderr=subprocess.PIPE,check=True,timeout=90).stdout
def sha(body): return hashlib.sha256(body).hexdigest()
def catalog(c): return inventory(c.execute('SELECT storage_key,bytes,sha256 FROM events_core.media_assets ORDER BY storage_key'))
def tables(c):
    c.execute("SET LOCAL TIME ZONE 'UTC'")
    names=c.execute("SELECT tablename FROM pg_tables WHERE schemaname='events_core' ORDER BY 1").fetchall()
    return {n:(len(rows),sha(json.dumps(rows,ensure_ascii=False,separators=(',',':')).encode())) for (n,) in names for rows in [c.execute(sql.SQL('SELECT to_jsonb(t)::text FROM events_core.{} t ORDER BY 1').format(sql.Identifier(n))).fetchall()]}
def dump_at(s): return cmd('pg_dump','-U','qa','-d',SOURCE,'-Fc','--snapshot='+s)
def add(c,asset,name,body):
    c.execute("INSERT INTO events_core.media_assets(id,org_id,storage_key,mime,bytes,sha256,status,access_class,created_at) VALUES(%s,'installation',%s,'application/octet-stream',%s,%s,'ready','private',now())",(asset,name,len(body),sha(body)))

try:
    for name,n in [('pdo-results.json',14),('registration-pdo-results.json',13)]:
        d=json.loads((qa/'target-v0418/registration/qa'/name).read_text());assert d['all_pass'] is True and len(d['checks'])==n and all(x['passed'] is True for x in d['checks'])
    with tempfile.TemporaryDirectory() as td:
        root=Path(td); media=root/'media';media.mkdir(); output=root/'output';output.mkdir();key=os.urandom(32)
        a,b,new,extra=b'old-cover-fixture',b'old-gallery-fixture',b'new-cover-fixture',b'new-gallery-fixture'
        for name,body in [('cover-v1.bin',a),('gallery-v1.bin',b)]: (media/name).write_bytes(body)
        cover,gallery,added=uuid.uuid4(),uuid.uuid4(),uuid.uuid4()
        with connect() as c:
            c.execute('SET ROLE events_owner; SET search_path=events_core,pg_catalog')
            c.execute((qa/'target-v0418/ticket/migrations/009_ticket_delivery_boundary.sql').read_text())
            assert c.execute('SELECT count(*) FROM media_assets').fetchone()[0]==0
            event=c.execute('SELECT id FROM events').fetchone()[0]
            add(c,cover,'cover-v1.bin',a);add(c,gallery,'gallery-v1.bin',b)
            c.execute("INSERT INTO event_media(event_id,asset_id,role,sort_order) VALUES(%s,%s,'cover',0),(%s,%s,'gallery',1)",(event,cover,event,gallery))
        with connect() as c:
            before=tables(c); expected=catalog(c)
        check('001-009 fixture with 43 tables and two media references',len(before)==43 and len(expected)==2 and before['event_media'][0]==2)
        def writer():
            # Files are placed before committing new DB references, old versions retained.
            (media/'cover-v2.bin').write_bytes(new);(media/'gallery-v2.bin').write_bytes(extra)
            with connect() as c:
                c.execute('UPDATE events_core.media_assets SET storage_key=%s,bytes=%s,sha256=%s WHERE id=%s',('cover-v2.bin',len(new),sha(new),cover))
                add(c,added,'gallery-v2.bin',extra)
                c.execute("INSERT INTO events_core.event_media(event_id,asset_id,role,sort_order) VALUES(%s,%s,'gallery',2)",(event,added))
                c.execute("UPDATE events_core.organizations SET name='QA after snapshot'")
            with connect() as c: check('separate writer committed while snapshot open',len(catalog(c))==3 and 'cover-v2.bin' in catalog(c))
        with connect() as c: blob=capture(c,dump_at,media,key,writer)
        dump,objects=validate(blob,key,expected)
        check('snapshot selects only pre-commit media bytes',objects=={'cover-v1.bin':a,'gallery-v1.bin':b})
        check('actual snapshot-bound custom dump',dump.startswith(b'PGDMP'))
        cmd('createdb','-U','qa',DEST)
        with connect(DEST) as c: check('empty isolated destination',c.execute("SELECT to_regnamespace('events_core') IS NULL").fetchone()[0])
        cmd('pg_restore','-U','qa','-d',DEST,'--exit-on-error','--single-transaction',input=dump)
        with connect(DEST) as c:
            actual=catalog(c); check('restore all 43 tables equals pre-write snapshot',tables(c)==before)
            check('restore catalog exact',actual==expected and validate(blob,key,actual)[1]==objects)
        with connect() as c: check('source retains concurrent commits',catalog(c)!=actual and c.execute("SELECT name FROM events_core.organizations").fetchone()[0]=='QA after snapshot')
        final=output/'known-good.backup';publish(blob,key,actual,final)
        check('verified package published atomically',final.read_bytes()==blob and final.stat().st_mode&0o777==0o600)
        def reject(name,fn,errors=(ValueError,OSError)):
            try: fn()
            except errors: check(name,True)
            else: check(name,False)
        # A new capture sees the new rows; deletion/corruption during capture must fail closed.
        def missing(): (media/'gallery-v2.bin').unlink()
        with connect() as c: reject('object removed during capture rejected',lambda:capture(c,dump_at,media,key,missing))
        (media/'gallery-v2.bin').write_bytes(extra)
        def corrupt(): (media/'cover-v2.bin').write_bytes(b'x'*len(new))
        with connect() as c: reject('same-size media replacement during capture rejected',lambda:capture(c,dump_at,media,key,corrupt))
        (media/'cover-v2.bin').write_bytes(new)
        def dump_fail(_): raise OSError('synthetic dump failure')
        with connect() as c: reject('dump failure rejected',lambda:capture(c,dump_fail,media,key))
        with connect() as c: fresh=capture(c,dump_at,media,key)
        with connect() as c: current=catalog(c)
        check('fresh capture after repair succeeds',set(validate(fresh,key,current)[1])==set(current))
        reject('wrong restored catalog rejected',lambda:validate(fresh,key,actual))
        # Real process interruption after writing and fsync, before exclusive publication.
        pid=os.fork()
        interrupted=output/'interrupted.backup'
        if pid==0:
            try: publish(fresh,key,current,interrupted,lambda:os._exit(73))
            finally: os._exit(74)
        _,status=os.waitpid(pid,0)
        check('abrupt process exit leaves no published backup',os.waitstatus_to_exitcode(status)==73 and not interrupted.exists() and len(list(output.glob('.partial-*')))==1)
        reject('existing backup cannot be overwritten',lambda:publish(fresh,key,current,final))
        check('last valid backup preserved after failures',final.read_bytes()==blob and list(output.glob('*.backup'))==[final] and validate(final.read_bytes(),key,actual)[1]==objects)
finally:
    report={'scope':'synthetic 001-009; exported PostgreSQL snapshot, independent writer connection and separate database in same cluster; bounded lab envelope and local POSIX publication; not production','checks':checks,'all_pass':len(checks)==17 and all(x['passed'] for x in checks)}
    Path(__file__).with_name('media-consistency-results.json').write_text(json.dumps(report,indent=2)+'\n')
    if not report['all_pass']: raise SystemExit(1)
