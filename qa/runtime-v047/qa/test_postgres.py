"""Run only on a fresh disposable PostgreSQL database. Requires psycopg 3.
No external providers, production secrets, or live data. Failure leaves schema for diagnosis.
"""
import os,sys,pathlib,uuid,hashlib,threading,concurrent.futures,json,datetime
R=pathlib.Path(__file__).resolve().parents[1]
if os.getenv('SOKNA_DISPOSABLE_DB')!='YES' or not os.getenv('SOKNA_TEST_DSN'):
    print('BLOCKED: explicit disposable database + DSN required');sys.exit(2)
try: import psycopg
except ImportError: print('BLOCKED: psycopg 3 not installed');sys.exit(2)
DSN=os.environ['SOKNA_TEST_DSN']; schema='events_qa_'+uuid.uuid4().hex
checks=[]
def record(name,ok):
    checks.append({'name':name,'passed':bool(ok)}); print(name, bool(ok)); assert ok,name
def connect():
    c=psycopg.connect(DSN,options='-c search_path='+schema+',pg_catalog -c statement_timeout=15000 -c lock_timeout=10000');return c
def uid():return uuid.uuid4()
def h(x):return hashlib.sha256(x.encode()).hexdigest()
actor,actor2,outsider,role,event,event2,tt,tt2,brand,res,ticket=[uid() for _ in range(11)]
try:
    with psycopg.connect(DSN) as c:
        db=c.execute('select current_database()').fetchone()[0]
        if not db.startswith('sokna_events_qa_'): raise RuntimeError('database name must start sokna_events_qa_')
        c.execute('CREATE SCHEMA '+schema)
    with connect() as c:
        c.execute('CREATE TABLE schema_migrations (name text primary key, sha256 text not null, applied_at timestamptz not null default now())')
        for p in sorted((R/'migrations').glob('*.sql')):
            digest=hashlib.sha256(p.read_bytes()).hexdigest()
            row=c.execute('SELECT sha256 FROM schema_migrations WHERE name=%s',(p.name,)).fetchone()
            if row:
                assert row[0]==digest;continue
            c.execute(p.read_text());c.execute('INSERT INTO schema_migrations(name,sha256) VALUES(%s,%s)',(p.name,digest))
        record('migrations applied',c.execute('select count(*) from schema_migrations').fetchone()[0]==3)
        c.execute("INSERT INTO organizations(id,name,timezone) VALUES('installation','QA','Asia/Tehran')")
        for a in (actor,actor2,outsider): c.execute("INSERT INTO users VALUES(%s,'installation',%s,'QA-not-a-real-password',1,now())",(a,str(a)))
        c.execute("INSERT INTO roles VALUES(%s,'QA')",(role,))
        for perm in ('reservations.write','admission.confirm:event'): c.execute('INSERT INTO role_permissions VALUES(%s,%s)',(role,perm))
        for a in (actor,actor2,outsider):c.execute('INSERT INTO user_roles VALUES(%s,%s)',(a,role))
        for e,t in ((event,tt),(event2,tt2)):
            c.execute("INSERT INTO events(id,org_id,title,venue,timezone,starts_at,ends_at,admission_from,admission_to,capacity,status,registration_status,version) VALUES(%s,'installation','QA','QA','Asia/Tehran',now(),now()+interval '1 day',now()-interval '1 hour',now()+interval '1 day',5,'active','open',1)",(e,))
            c.execute("INSERT INTO ticket_types(id,event_id,name,price_irr,enabled) VALUES(%s,%s,'QA',100000,1)",(t,e))
            for a in (actor,actor2):c.execute('INSERT INTO event_access VALUES(%s,%s)',(a,e))
        c.execute("INSERT INTO brand_profiles(id,org_id,revision,display_name,product_name,profile_json,created_at) VALUES(%s,'installation',1,'QA','QA','{}',now())",(brand,))
        c.execute("INSERT INTO reservations(id,event_id,booking_code,first_name_snapshot,last_name_snapshot,source,category,status,quantity,version,created_at) VALUES(%s,%s,'QA-TICKET','QA','QA','in_person','free','confirmed',4,1,now())",(res,event2))
        c.execute("INSERT INTO tickets(id,reservation_id,version,token_hash,token_ciphertext,key_version,brand_profile_id,display_snapshot_json,status,issued_at) VALUES(%s,%s,1,%s,'QA-only','QA',%s,'{}','active',now())",(ticket,res,h('fixture'),brand))
    def hold(a,key,qty=4,e=event,t=tt,hashvalue=None):
        with connect() as c:return c.execute('SELECT hold_reservation(%s,%s,%s,%s,%s,%s,%s,%s,%s,%s)',(a,e,t,'QA','QA',None,'in_person',qty,key,hashvalue or h(key))).fetchone()[0]
    def admit(a,key,qty=3,e=event2):
        with connect() as c:return c.execute('SELECT admit_group(%s,%s,%s,%s,%s,%s,%s)',(a,e,res,ticket,qty,key,h(key))).fetchone()[0]
    def race(f):
        barrier=threading.Barrier(2)
        def go(a,k):
            barrier.wait(timeout=10)
            try:return ('ok',f(a,k))
            except psycopg.Error as exc:return (exc.sqlstate,str(exc).splitlines()[0])
        with concurrent.futures.ThreadPoolExecutor(2) as pool:
            jobs=[pool.submit(go,a,k) for a,k in [(actor,'race1'),(actor2,'race2')]]
            return [j.result(timeout=30) for j in jobs]
    def reject(name,fn,code,phrase=None):
        try:fn()
        except psycopg.Error as e: record(name,e.sqlstate==code and (phrase is None or phrase in str(e)));return
        record(name,False)
    results=race(hold);record('two sessions capacity 4+4 / 5',sorted(x[0] for x in results)==['23514','ok'] and any('capacity insufficient' in str(x[1]) for x in results if x[0]!='ok'))
    winner=0 if results[0][0]=='ok' else 1;wa=(actor,actor2)[winner];wk=('race1','race2')[winner]
    record('hold identical retry returns same ID',hold(wa,wk)==results[winner][1]);reject('hold changed payload same key',lambda:hold(wa,wk,hashvalue=h('different')),'23514','idempotency mismatch')
    reject('out of scope hold',lambda:hold(outsider,'outside',1),'42501');reject('wrong ticket type',lambda:hold(actor,'wrongtype',1,t=tt2),'23514','invalid ticket type')
    record('remaining single seat',hold(actor,'last',1)['quantity']==1)
    reject('full event',lambda:hold(actor,'full',1),'23514','capacity insufficient')
    results=race(admit);record('two sessions group admission 3+3 / 4',sorted(x[0] for x in results)==['23514','ok'] and any('admission exceeds remaining' in str(x[1]) for x in results if x[0]!='ok'))
    winner=0 if results[0][0]=='ok' else 1;wa=(actor,actor2)[winner];wk=('race1','race2')[winner]
    record('admission identical retry',admit(wa,wk)==results[winner][1]);record('final remaining entry',admit(actor,'last-admit',1)['remaining']==0)
    reject('repeat admission new key',lambda:admit(actor,'repeat',1),'23514');reject('wrong event admission',lambda:admit(actor,'wrong-event',1,e=event),'23514');reject('out of scope admission',lambda:admit(outsider,'outside-admit',1),'42501')
    with connect() as c:
        record('ledger and counter match',c.execute('SELECT admitted_count,(SELECT sum(delta) FROM admissions WHERE reservation_id=%s) FROM reservations WHERE id=%s',(res,res)).fetchone()==(4,4))
        record('event total capacity',c.execute("SELECT sum(quantity) FROM reservations WHERE event_id=%s AND status='held'",(event,)).fetchone()[0]==5)
    def mutate():
        with connect() as c:c.execute('UPDATE admissions SET delta=1 WHERE reservation_id=%s',(res,))
    reject('immutable admission history',mutate,'23514','immutable history')
finally:
    out={'schema':schema,'checks':checks,'all_pass':len(checks)==17 and all(x['passed'] for x in checks),'note':'disposable schema retained; remove manually after evidence review'}
    (R/'qa/postgres-run-results.json').write_text(json.dumps(out,indent=2)); print(json.dumps(out))
