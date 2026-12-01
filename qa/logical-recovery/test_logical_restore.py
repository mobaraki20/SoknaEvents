"""Independent QA test of logical recovery of schema 001–009.
Uses only the existing synthetic registration fixture. No keyring recovery,
no live data, no backup artifacts or credential material exported.
"""
import hashlib
import struct
import zlib
import json
import os
import re
import subprocess
import sys
import tempfile
import uuid
from pathlib import Path
import psycopg
from psycopg import sql
from psycopg.conninfo import conninfo_to_dict

ROOT = Path(__file__).resolve().parents[2]
# In GitHub: qa/logical-recovery/test_logical_restore.py
QA = ROOT / 'qa'
SOURCE = 'sokna_events_qa_ci'
DEST = 'sokna_events_qa_logical_restore'
DSN = os.environ['SOKNA_TEST_DSN']
C = os.environ['PG_CONTAINER']
info = conninfo_to_dict(DSN)
assert os.environ.get('SOKNA_DISPOSABLE_DB') == 'YES'
assert re.fullmatch(r'[0-9a-f]{64}', C)
assert info['host'] == '127.0.0.1' and info['dbname'] == SOURCE and info['user'] == 'qa'
checks = []
result = Path(__file__).with_name('logical-restore-results.json')
def check(name, ok):
    checks.append({'name': name, 'passed': bool(ok)})
    print(name, bool(ok), flush=True)
    if not ok:
        raise AssertionError(name)
def cmd(*args, input=None):
    return subprocess.run(['docker','exec','-i',C,*args],input=input,stdout=subprocess.PIPE,stderr=subprocess.PIPE,check=True,timeout=90).stdout

def digest(data):
    return hashlib.sha256(data).hexdigest()

def connect(db=SOURCE, **kw):
    return psycopg.connect(DSN, dbname=db, **kw)

def snapshot(c):
    c.execute("SET LOCAL TIME ZONE 'UTC'")
    tables = c.execute("SELECT tablename FROM pg_tables WHERE schemaname='events_core' ORDER BY tablename").fetchall()
    output = {}
    for (name,) in tables:
        rows = c.execute(sql.SQL('SELECT to_jsonb(t)::text FROM events_core.{} t ORDER BY 1').format(sql.Identifier(name))).fetchall()
        output[name] = (len(rows),digest(json.dumps(rows,ensure_ascii=False,separators=(',',':')).encode()))
    return output

def catalog(c):
    c.execute("SET LOCAL search_path=events_core,pg_catalog")
    # Compare normalized owner/ACL entries and actual definitions, not OIDs.
    return [c.execute(q).fetchall() for q in [
        "SELECT nspname,nspowner::regrole::text,ARRAY(SELECT x::text FROM unnest(nspacl) x ORDER BY x::text) FROM pg_namespace WHERE nspname='events_core'",
        "SELECT relname,relkind,relowner::regrole::text,ARRAY(SELECT x::text FROM unnest(coalesce(relacl,acldefault(CASE WHEN relkind='S' THEN 'S'::\"char\" ELSE 'r'::\"char\" END,relowner))) x ORDER BY x::text) FROM pg_class WHERE relnamespace='events_core'::regnamespace AND relkind IN ('r','S') ORDER BY 1",
        "SELECT proname,pg_get_function_identity_arguments(oid),proowner::regrole::text,prosecdef,proconfig,ARRAY(SELECT x::text FROM unnest(proacl) x ORDER BY x::text),pg_get_functiondef(oid) FROM pg_proc WHERE pronamespace='events_core'::regnamespace ORDER BY 1,2",
        "SELECT conrelid::regclass::text,conname,pg_get_constraintdef(oid) FROM pg_constraint WHERE connamespace='events_core'::regnamespace ORDER BY 1,2",
        "SELECT indexname,indexdef FROM pg_indexes WHERE schemaname='events_core' ORDER BY 1",
        "SELECT tgrelid::regclass::text,tgname,tgenabled,pg_get_triggerdef(oid) FROM pg_trigger WHERE NOT tgisinternal AND tgrelid IN (SELECT oid FROM pg_class WHERE relnamespace='events_core'::regnamespace) ORDER BY 1,2"
    ]]

def compare_catalog(before, after):
    groups=['schema','tables','functions','constraints','indexes','triggers']
    for group,left,right in zip(groups,before,after):
        if left==right:
            print('catalog',group,'MATCH',len(left),flush=True)
            continue
        print('catalog',group,'DIFFERENCE',len(left),len(right),flush=True)
        nkey=2 if group in ('functions','constraints','triggers') else 1
        a={tuple(x[:nkey]):x for x in left}; b={tuple(x[:nkey]):x for x in right}
        for k in sorted(a.keys() | b.keys()):
            x=a.get(k); y=b.get(k)
            if x==y:continue
            if x is None or y is None:
                print('catalog missing object',group,k,x is None,y is None,flush=True)
            else:
                for i,(l,r) in enumerate(zip(x,y)):
                    if l==r:continue
                    if group=='functions' and i==5:
                        print('catalog synthetic ACL',group,k,i,l,r,flush=True)
                    elif group=='tables' and i==3 or group=='schema' and i==2:
                        print('catalog synthetic ACL',group,k,i,l,r,flush=True)
                    else:
                        print('catalog value hash mismatch',group,k,i,digest(repr(l).encode()),digest(repr(r).encode()),flush=True)
    return before==after

def default_acl(c):
    return c.execute("SELECT defaclrole::regrole::text, defaclnamespace, defaclobjtype, ARRAY(SELECT x::text FROM unnest(defaclacl) x ORDER BY x::text) FROM pg_default_acl WHERE defaclrole='events_owner'::regrole AND defaclnamespace=0 ORDER BY 1,3").fetchall()

try:
    # Existing verified registration runner applies 001–008 and leaves a paid,
    # partially admitted ticket in the disposable database. Apply 009 unchanged.
    for name,n in [('pdo-results.json',14),('registration-pdo-results.json',13)]:
        d=json.loads((QA/'target-v0418/registration/qa'/name).read_text())
        assert d['all_pass'] is True and len(d['checks'])==n and all(x['passed'] is True for x in d['checks'])
    with connect() as c:
        c.execute('SET ROLE events_owner; SET search_path=events_core,pg_catalog')
        c.execute((QA/'target-v0418/ticket/migrations/009_ticket_delivery_boundary.sql').read_text())
        c.execute("UPDATE users SET enabled=1 WHERE username='qa-staff'")
        actor=c.execute("SELECT id FROM users WHERE username='qa-staff'").fetchone()[0]
        event=c.execute('SELECT id FROM events').fetchone()[0]
        def pixel_png(rgb):
            def chunk(kind,data):
                return struct.pack('>I',len(data))+kind+data+struct.pack('>I',zlib.crc32(kind+data)&0xffffffff)
            return b'\x89PNG\r\n\x1a\n'+chunk(b'IHDR',struct.pack('>IIBBBBB',1,1,8,2,0,0,0))+chunk(b'IDAT',zlib.compress(b'\x00'+bytes(rgb)))+chunk(b'IEND',b'')
        media={'cover.png':pixel_png((18,82,70)),'gallery.png':pixel_png((200,170,100))}
        # Newly generated single-pixel QA images, not actual user uploads.
        for i,(name,body) in enumerate(media.items()):
            asset=uuid.uuid4()
            c.execute("INSERT INTO media_assets(id,org_id,storage_key,mime,bytes,sha256,status,access_class,created_at) VALUES(%s,'installation',%s,'image/png',%s,%s,'ready','public_derivative',now())",(asset,name,len(body),digest(body)))
            c.execute('INSERT INTO event_media(event_id,asset_id,role,sort_order) VALUES(%s,%s,%s,%s)',(event,asset,'cover' if i==0 else 'gallery',i))
        check('001-009 fixture and prerequisite checks', c.execute("SELECT count(*) FROM pg_proc WHERE pronamespace='events_core'::regnamespace AND proname='runtime_ticket_material'").fetchone()[0]==1)
        partial=c.execute("SELECT count(*) FROM reservations WHERE status='confirmed' AND admitted_count>0 AND admitted_count<quantity").fetchone()[0]
        check('paid and partially admitted source',partial==1 and c.execute("SELECT count(*) FROM payment_entries WHERE kind='receipt'").fetchone()[0]>0)
        before=snapshot(c); definitions=catalog(c); global_defaults=default_acl(c)
        check('all core tables and business records',len(before)>=43 and all(before[t][0]>0 for t in ('reservations','tickets','payment_entries','admissions','event_media','audit_events')))
    dump=cmd('pg_dump','-U','qa','-d',SOURCE,'-Fc')
    check('actual custom-format logical dump',dump.startswith(b'PGDMP'))
    with tempfile.TemporaryDirectory() as td:
        # Use the already-tested envelope module, without storing or transporting
        # any ticket key material. Ephemeral package key exists only in this test.
        sys.path.insert(0,str(QA/'backup-v049/src'))
        from backup_lab import encode,decode,restore_files
        package_key=os.urandom(32)
        package=encode(dump,media,{'scope':'synthetic-ci-only','schema':'events_core'},package_key)
        _,decoded,objects=decode(package,package_key)
        check('authenticated dump and media only',decoded==dump and objects==media)
        target=Path(td)/'isolated'
        restore_files(package,package_key,target)
        check('isolated media bytes match',all((target/'media'/n).read_bytes()==v for n,v in media.items()))
        # Source is changed after capture to prove restore never overwrites it.
        with connect() as c:
            c.execute("UPDATE events_core.organizations SET name='QA after capture'")
        cmd('createdb','-U','qa',DEST)
        with connect(DEST) as c:
            check('empty separate destination',c.execute("SELECT to_regnamespace('events_core') IS NULL").fetchone()[0])
        cmd('pg_restore','-U','qa','-d',DEST,'--exit-on-error','--single-transaction',input=(target/'database.dump').read_bytes())
        check('actual restore completed',True)
        with connect(DEST) as c:
            check('all table contents match',snapshot(c)==before)
            actual_catalog=catalog(c)
            actual_defaults=default_acl(c)
            check('database-wide default ACLs preserved',bool(global_defaults) and global_defaults==actual_defaults)
            check('owners ACL definitions constraints indexes triggers match',compare_catalog(definitions,actual_catalog))
            records=c.execute('SELECT storage_key,bytes,sha256 FROM events_core.media_assets').fetchall()
            check('restored media references match',len(records)==len(media) and all(n in media and len((target/'media'/n).read_bytes())==b and digest((target/'media'/n).read_bytes())==h for n,b,h in records))
            check('admission ledger matches counter',c.execute('SELECT count(*) FROM events_core.reservations r WHERE admitted_count <> coalesce((SELECT sum(delta) FROM events_core.admissions a WHERE a.reservation_id=r.id),0)').fetchone()[0]==0)
        # Existing disposable role is used, not recreated on a clean cluster.
        with connect(DEST,user='events_runtime',password='disposable-runtime-only',autocommit=True) as c:
            check('restored restricted role can authenticate and read scoped events',c.execute('SELECT current_user').fetchone()[0]=='events_runtime' and c.execute('SELECT events_core.runtime_actor_enabled(%s)',(actor,)).fetchone()[0] is True and len(c.execute('SELECT events_core.runtime_registration_events(%s)',(actor,)).fetchone()[0])==1)
            denied=False
            try:
                c.execute('SELECT * FROM events_core.tickets')
            except psycopg.errors.InsufficientPrivilege:
                denied=True
            check('restored direct table access denied',denied)
        with connect() as c:
            check('source post-capture unchanged',c.execute('SELECT name FROM events_core.organizations').fetchone()[0]=='QA after capture')
finally:
    result.write_text(json.dumps({'scope':'001–009 whole-database synthetic logical recovery with normalized effective ACL and global default ACL; same disposable cluster; no keyring or original QR token recovery; no clean-host globals or PITR','checks':checks,'all_pass':len(checks)==16 and all(x['passed'] for x in checks)},indent=2)+'\n')
