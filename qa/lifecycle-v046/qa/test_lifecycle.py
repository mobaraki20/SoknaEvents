"""Disposable PostgreSQL integration test. No production data. Requires psycopg 3."""
import os,sys,pathlib,uuid,hashlib,threading,concurrent.futures,json
import psycopg
R=pathlib.Path(__file__).resolve().parents[1]
assert os.getenv('SOKNA_DISPOSABLE_DB')=='YES'
DSN=os.environ['SOKNA_TEST_DSN']; schema='events_lifecycle_'+uuid.uuid4().hex
checks=[]
def record(name,ok):
    checks.append({'name':name,'passed':bool(ok)});print(name,bool(ok),flush=True);assert ok,name
def connect():return psycopg.connect(DSN,options='-c search_path='+schema+',pg_catalog -c statement_timeout=15000 -c lock_timeout=10000')
def uid():return uuid.uuid4()
def h(x):return hashlib.sha256(x.encode()).hexdigest()
def reject(name,fn,code='23514'):
    try:fn()
    except psycopg.Error as e:record(name,e.sqlstate==code);return
    record(name,False)
actor,other,limited,outside,role,role2,ev,ev2,paid,free,brand=[uid() for _ in range(11)]
def hold(key,qty=1,t=paid,e=ev):
    with connect() as c:return c.execute('SELECT hold_reservation(%s,%s,%s,%s,%s,%s,%s,%s,%s,%s)',(actor,e,t,'QA','Fixture',None,'in_person',qty,key,h(key))).fetchone()[0]['reservation_id']
def confirm(r,key,amount=100000,method='cash',a=actor,e=ev,token=None):
    with connect() as c:return c.execute('SELECT confirm_manual_reservation(%s,%s,%s,%s,%s,%s,%s,%s,%s,%s)',(a,e,r,amount,method,None,token or h(key),'QA-ciphertext-not-real','QA-key',key)).fetchone()[0]
def expire(a=actor,limit=100):
    with connect() as c:return c.execute('SELECT expire_event_holds(%s,%s,%s)',(a,ev,limit)).fetchone()[0]
def make_expired(r):
    with connect() as c:c.execute("UPDATE reservations SET expires_at=now()-interval '1 second' WHERE id=%s",(r,))
def state(r):
    with connect() as c:return c.execute('SELECT status,(SELECT count(*) FROM payment_entries WHERE reservation_id=%s),(SELECT count(*) FROM tickets WHERE reservation_id=%s) FROM reservations WHERE id=%s',(r,r,r)).fetchone()
try:
    with psycopg.connect(DSN) as c:
        assert c.execute('SELECT current_database()').fetchone()[0].startswith('sokna_events_qa_')
        c.execute('CREATE SCHEMA '+schema)
    with connect() as c:
        for p in sorted((R/'migrations').glob('*.sql')):c.execute(p.read_text())
        record('four migrations applied',c.execute("SELECT count(*) FROM information_schema.tables WHERE table_schema=%s",(schema,)).fetchone()[0]==43)
        c.execute("INSERT INTO organizations(id,name,timezone) VALUES('installation','QA','Asia/Tehran')")
        for a in (actor,other,limited,outside):c.execute("INSERT INTO users VALUES(%s,'installation',%s,'QA-not-a-real-password',1,now())",(a,str(a)))
        for rr,name in ((role,'QA-full'),(role2,'QA-limited')):c.execute('INSERT INTO roles VALUES(%s,%s)',(rr,name))
        for rr,perms in ((role,('reservations.write','reservations.confirm','payments.manual','admission.confirm:event')),(role2,('reservations.confirm',))):
            for perm in perms:c.execute('INSERT INTO role_permissions VALUES(%s,%s)',(rr,perm))
        for a in (actor,other,outside):c.execute('INSERT INTO user_roles VALUES(%s,%s)',(a,role))
        c.execute('INSERT INTO user_roles VALUES(%s,%s)',(limited,role2))
        for e in (ev,ev2):
            c.execute("INSERT INTO events(id,org_id,title,venue,timezone,starts_at,ends_at,admission_from,admission_to,capacity,status,registration_status,version) VALUES(%s,'installation','QA','QA','Asia/Tehran',now(),now()+interval '1 day',now()-interval '1 hour',now()+interval '1 day',100,'active','open',1)",(e,))
            for a in (actor,other,limited):c.execute('INSERT INTO event_access VALUES(%s,%s)',(a,e))
        for t,price in ((paid,100000),(free,0)):c.execute("INSERT INTO ticket_types(id,event_id,name,price_irr,enabled) VALUES(%s,%s,'QA',%s,1)",(t,ev,price))
        c.execute("INSERT INTO brand_profiles(id,org_id,revision,display_name,product_name,profile_json,created_at) VALUES(%s,'installation',1,'QA','QA','{}',now())",(brand,))
        c.execute("UPDATE organizations SET active_brand_profile_id=%s WHERE id='installation'",(brand,))
    r=hold('paid',2)
    reject('underpayment rejected',lambda:confirm(r,'under',100000));record('failed confirmation leaves no receipt or ticket',state(r)==('held',0,0))
    reject('overpayment rejected',lambda:confirm(r,'over',300000))
    reject('missing payment permission',lambda:confirm(r,'limited',200000,a=limited),'42501')
    reject('out of scope confirmation',lambda:confirm(r,'outside',200000,a=outside),'42501')
    reject('wrong event confirmation',lambda:confirm(r,'wrong-event',200000,e=ev2))
    result=confirm(r,'paid-confirm',200000);record('paid confirmation atomic',state(r)==('confirmed',1,1) and result['amount_irr']=='200000')
    record('identical retry keeps original ticket',confirm(r,'paid-confirm',200000,token=h('regenerated'))==result)
    reject('same key changed payment rejected',lambda:confirm(r,'paid-confirm',100000))
    reject('new key cannot reconfirm',lambda:confirm(r,'new-key',200000))
    with connect() as c:
        record('receipt and brand snapshot',c.execute('SELECT p.amount_irr,t.brand_profile_id,t.display_snapshot_json->>\'quantity\' FROM payment_entries p JOIN tickets t ON t.reservation_id=p.reservation_id WHERE p.reservation_id=%s',(r,)).fetchone()==(200000,brand,'2'))
    f=hold('free',t=free);reject('free cannot collect payment',lambda:confirm(f,'free-paid',100000));fr=confirm(f,'free-confirm',0,'none',a=limited);record('free confirmation no receipt',state(f)==('confirmed',0,1))
    x=hold('expired');make_expired(x);reject('expired hold cannot confirm',lambda:confirm(x,'late'));record('expiry transitions once',expire()==1 and expire()==0 and state(x)==('expired',0,0))
    reject('expiry scope enforced',lambda:expire(outside),'42501')
    reject('expiry batch limit enforced',lambda:expire(limit=0),'22023')
    y=hold('race');barrier=threading.Barrier(2)
    def go(a,k):
        barrier.wait(timeout=10)
        try:return ('ok',confirm(y,k,a=a))
        except psycopg.Error as e:return (e.sqlstate,None)
    with concurrent.futures.ThreadPoolExecutor(2) as pool:
        futures=[pool.submit(go,a,k) for a,k in ((actor,'race-a'),(other,'race-b'))];rs=[f.result(timeout=30) for f in futures]
    record('concurrent confirmation exactly once',sorted(q[0] for q in rs)==['23514','ok'] and state(y)==('confirmed',1,1))
    z=hold('duplicate-token');reject('duplicate token rolls back receipt',lambda:confirm(z,'duplicate-token-confirm',token=h('paid-confirm')),'23505');record('transaction rollback preserves hold',state(z)==('held',0,0))
    with connect() as c:
        ans=c.execute('SELECT admit_group(%s,%s,%s,%s,%s,%s,%s)',(actor,ev,r,result['ticket_id'],1,'admit-issued',h('admit-issued'))).fetchone()[0]
        record('issued ticket works with unchanged admission',ans['remaining']==1)
    record('response contains no token material',not any('token' in k for k in result))
finally:
    out={'schema':schema,'checks':checks,'all_pass':len(checks)==23 and all(x['passed'] for x in checks),'note':'disposable container only; runtime grants and cryptographic token generation not tested'}
    (R/'qa/lifecycle-results.json').write_text(json.dumps(out,indent=2));print(json.dumps(out),flush=True)
    if not out['all_pass']:sys.exit(1)
