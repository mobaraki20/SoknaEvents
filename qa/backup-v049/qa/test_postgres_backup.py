"""Disposable PostgreSQL 16 CI: baseline product schema + actual pg_dump/restore.
Source must already be seeded by unchanged 17-scenario runner; no live use.
No external vault, production keys, PITR, or concurrent writer guarantee.
"""
import base64, json, os, re, secrets, subprocess, sys, tempfile, uuid
from pathlib import Path
import psycopg
from psycopg import sql
sys.path.insert(0,str(Path(__file__).resolve().parents[1]/'src'))
from backup_lab import encode,decode,restore_files,digest,descriptor
checks=[]
def check(n,ok):checks.append({'name':n,'passed':bool(ok)});print(n,bool(ok));assert ok,n
BASE=Path(__file__).resolve().parents[2]/'db-v0.4.1'; DB='sokna_events_qa_ci'; DEST='sokna_events_qa_restore'; container=os.environ.get('PG_CONTAINER','')
if os.environ.get('SOKNA_DISPOSABLE_DB')!='YES' or not re.fullmatch('[a-f0-9]{64}',container):raise RuntimeError('disposable CI only')
DSN=os.environ['SOKNA_TEST_DSN'];conninfo=psycopg.conninfo.conninfo_to_dict(DSN)
if conninfo.get('host')!='127.0.0.1' or conninfo.get('dbname')!=DB or conninfo.get('user')!='qa':raise RuntimeError('wrong source')
def docker(*args,input=None):return subprocess.run(['docker','exec','-i',container,*args],input=input,stdout=subprocess.PIPE,stderr=subprocess.PIPE,check=True,timeout=60).stdout
def snapshots(c,schema):
    tables=c.execute('SELECT tablename FROM pg_tables WHERE schemaname=%s ORDER BY tablename',(schema,)).fetchall(); result={}
    for (name,) in tables:
        q=sql.SQL("SELECT count(*),coalesce(jsonb_agg(to_jsonb(t) ORDER BY to_jsonb(t)::text),'[]'::jsonb)::text FROM {}.{} t").format(sql.Identifier(schema),sql.Identifier(name))
        n,text=c.execute(q).fetchone();result[name]={'rows':n,'sha256':digest(text.encode())}
    return result
# Tiny actual PNG as a synthetic media object.
image=base64.b64decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRioAAAAASUVORK5CYII=');media={'cover.png':image}; key=secrets.token_bytes(32)
try:
    baseline=json.loads((BASE/'qa/postgres-run-results.json').read_text());schema=baseline['schema'];check('baseline evidence 17/17',baseline['all_pass'] and len(baseline['checks'])==17 and re.fullmatch('events_qa_[a-f0-9]{32}',schema))
    with psycopg.connect(DSN) as c:
        c.execute(sql.SQL('SET LOCAL search_path TO {},pg_catalog').format(sql.Identifier(schema)));aid=uuid.uuid4();event=c.execute('SELECT id FROM events ORDER BY id LIMIT 1').fetchone()[0]
        c.execute("INSERT INTO media_assets(id,org_id,storage_key,mime,bytes,sha256,width,height,status,access_class,created_at) VALUES(%s,'installation','cover.png','image/png',%s,%s,1,1,'ready','public_derivative',now())",(aid,len(image),digest(image)))
        c.execute("INSERT INTO event_media(event_id,asset_id,role,sort_order) VALUES(%s,%s,'cover',0)",(event,aid));before=snapshots(c,schema)
    check('source contains actual tables and admissions',len(before)>=43 and before['admissions']['rows']>0 and before['event_media']['rows']==1)
    dump=docker('pg_dump','-U','qa','-d',DB,'-n',schema,'-Fc','--no-owner','--no-privileges');check('actual custom-format pg_dump',dump.startswith(b'PGDMP'))
    blob=encode(dump,media,{'scope':'synthetic-ci-only','schema':schema,'source_tables':before},key)
    m,d,files=decode(blob,key);check('authenticated dump and media',d==dump and files==media)
    # Post-backup source mutation: evidence restore does not roll source back.
    with psycopg.connect(DSN) as c:c.execute(sql.SQL('UPDATE {}.organizations SET name=%s').format(sql.Identifier(schema)),('QA post-backup',))
    with tempfile.TemporaryDirectory() as td:
        dest=Path(td)/'isolated';restore_files(blob,key,dest);check('isolated media hash',descriptor((dest/'media/cover.png').read_bytes())==m['media']['cover.png'])
        docker('createdb','-U','qa',DEST);check('fresh restore database',True)
        docker('pg_restore','-U','qa','-d',DEST,'--exit-on-error','--single-transaction','--no-owner','--no-privileges',input=(dest/'database.dump').read_bytes());check('actual pg_restore',True)
        with psycopg.connect(DSN,dbname=DEST) as c:
            after=snapshots(c,schema);check('every table row count and digest matches',after==before)
            row=c.execute(sql.SQL('SELECT m.storage_key,m.bytes,m.sha256 FROM {}.event_media e JOIN {}.media_assets m ON m.id=e.asset_id').format(sql.Identifier(schema),sql.Identifier(schema))).fetchone();check('restored DB media reference matches bytes',row==('cover.png',len(image),digest(image)))
            c.execute(sql.SQL('SET LOCAL search_path TO {},pg_catalog').format(sql.Identifier(schema)));check('restored admission ledger matches counter',c.execute('SELECT count(*) FROM reservations r WHERE admitted_count <> coalesce((SELECT sum(delta) FROM admissions a WHERE a.reservation_id=r.id),0)').fetchone()[0]==0)
        with psycopg.connect(DSN) as c:check('source post-backup change untouched',c.execute(sql.SQL('SELECT name FROM {}.organizations').format(sql.Identifier(schema))).fetchone()[0]=='QA post-backup')
finally:
    out={'scope':'real logical backup/restore of original 001–003 fixture schema with media, disposable CI, writes deliberately paused during capture','checks':checks,'all_pass':len(checks)==11 and all(c['passed'] for c in checks)};Path(__file__).with_name('backup-results.json').write_text(json.dumps(out,indent=2));print(json.dumps(out))
