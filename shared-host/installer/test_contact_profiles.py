"""Exact disposable CRM v7 clean install, scoped identity, and encrypted restore.
No production authorization or upgrade qualification is implied.
"""
import hashlib,json,os,uuid,urllib.parse
from datetime import datetime,timedelta
from pathlib import Path
from zoneinfo import ZoneInfo
from test_standalone_v3 import exercise,restore_exercise

def exercise_crm_zip(package,inventory,targets,request,fields,tablecount,root,check,port):
    assert os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('SOKNA_DISPOSABLE_DB')=='YES'
    sha=lambda b:hashlib.sha256(b).hexdigest()
    inv=json.loads(Path(inventory).read_text());assert inv['schema_profile']=='allocation-crm-v7' and inv['source_commit']==os.environ['GITHUB_SHA']
    src,dest=targets
    receipt=exercise(package,inventory,[src],request,fields,tablecount,root,check,port=port)
    def client(target,user=None,password=None):
        host,prefix,web,db,mode=target;cfg=fields(db)
        path=lambda op:prefix+'/api.php?route='+urllib.parse.quote(op,safe='')
        st,raw,h=request(host,path('session'));assert st==200
        auth={'Cookie':h['Set-Cookie'].split(';')[0],'X-CSRF-Token':json.loads(raw)['csrf']}
        st,raw,h=request(host,path('login'),extra=auth,jsonbody={'username':user or cfg['admin_user'],'password':password or cfg['admin_password']});assert st==200 and json.loads(raw)['authenticated']
        auth={'Cookie':h.get('Set-Cookie',auth['Cookie']).split(';')[0],'X-CSRF-Token':json.loads(raw)['csrf']}
        def api(op,body=None,status=200):
            st,raw,_=request(host,path(op),extra=auth,jsonbody=body);assert st==status,(op,st,status,raw[:200]);return json.loads(raw)
        return cfg,api,auth,path
    cfg,api,auth,path=client(src)
    assert sha((root(src[2])/'core/schema.sql').read_bytes())==inv['schema_sha256']
    phone='+989120000000';events=[];reservations=[]
    start=datetime.now(ZoneInfo('Asia/Tehran'))+timedelta(days=2)
    for i in range(3):
        e=str(uuid.uuid4());events.append(e)
        api('manage/save',{'id':e,'version':0,'title':'رویداد مخاطب '+str(i),'venue':'نمونه','starts_at':start.strftime('%Y-%m-%dT%H:%M'),'ends_at':(start+timedelta(hours=2)).strftime('%Y-%m-%dT%H:%M'),'capacity':5,'slug':'crm-fixture-'+str(i),'summary':'داده مصنوعی','price_irr':'650000'})
        for v,act in enumerate(('schedule','open','publish'),1):api('manage/action',{'id':e,'version':v,'action':act})
        typ=api('registration/catalog',{'event':e})['types'][0]['id']
        r=api('hold',{'event':e,'type':typ,'first':'نام تاریخی '+str(i),'last':'آزمایشی','phone':phone,'source':'in_person','quantity':1,'key':uuid.uuid4().hex})['reservation_id'];reservations.append(r)
        api('confirm',{'event':e,'reservation':r,'amount_irr':'650000','method':'cash','reference':None,'key':uuid.uuid4().hex})
    def history(call):
        return [{'ticket':call('ticket/retrieve',{'event':e,'reservation':r}),'finance':call('report/summary',{'event':e})['finance']} for e,r in zip(events,reservations)]
    before=history(api)
    a,b,c=events;ra,rb,rc=reservations
    ids=[str(uuid.uuid4()),str(uuid.uuid4())]
    save=lambda e,i,v,n:{'event':e,'contact':i,'version':v,'first':n,'last':'مخاطب آزمایشی','phone':phone,'key':uuid.uuid4().hex}
    query={'event':a,'phone':phone,'after':None}
    assert api('registration/contact-profiles',query)['profiles']==[]
    d=save(a,ids[0],0,'شخص اول');assert api('registration/contact-save',d)==api('registration/contact-save',d)=={'id':ids[0],'version':1}
    api('registration/contact-save',save(c,ids[1],0,'شخص دوم'))
    assert {x['id'] for x in api('registration/contact-profiles',query)['profiles']}==set(ids)
    detail=lambda e,i:{'event':e,'contact':i,'after':None}
    assert api('registration/contact-detail',detail(a,ids[0]))['rows']==[]
    assert api('registration/contact-detail',detail(c,ids[1]))['rows']==[]
    check('CRM independent identities with shared mobile and no implicit reservation linkage',True)
    edit=save(a,ids[0],1,'نام اصلاح شده');assert api('registration/contact-save',edit)=={'id':ids[0],'version':2}
    api('registration/contact-save',save(a,ids[0],1,'ویرایش کهنه'),409)
    def link(e,r,i,previous=None):
        return {'event':e,'reservation':r,'contact':i,'previous':previous,'confirmed':True,'key':uuid.uuid4().hex}
    l=link(a,ra,ids[0]);api('registration/contact-link',l|{'confirmed':False},400)
    api('registration/contact-link',link(a,rc,ids[0]),403)
    assert api('registration/contact-link',l)==api('registration/contact-link',l)=={'reservation':ra,'contact':ids[0]}
    api('registration/contact-link',link(b,rb,ids[0]));api('registration/contact-link',link(c,rc,ids[1]))
    api('registration/contact-link',link(a,ra,ids[1]),409)
    api('registration/contact-link',link(b,rb,None,ids[0]))
    assert api('registration/contact-link-state',{'event':b,'reservation':rb})['contact'] is None
    api('registration/contact-link',link(b,rb,ids[0]))
    assert {x['id'] for x in api('registration/contact-detail',detail(a,ids[0]))['rows']}=={ra,rb}
    assert history(api)==before
    check('CRM explicit link/unlink, replay, stale revision, and historical ticket and finance invariants',True)
    roles={r['name']:r['id'] for r in api('iam/list',{})['roles']}
    username='crm-fixture-staff';password='Synthetic CRM staff 1405!'
    api('iam/create',{'manager_username':cfg['admin_user'],'manager_password':cfg['admin_password'],'username':username,'password':password,'role':roles['stage-registration'],'events':[a]})
    _,staff,_,_=client(src,username,password)
    scoped=staff('registration/contact-profiles',query);assert scoped['can_create'] is False and [x['id'] for x in scoped['profiles']]==[ids[0]]
    visible=staff('registration/contact-detail',detail(a,ids[0]));assert visible['profile']['editable'] is False and [x['id'] for x in visible['rows']]==[ra]
    staff('registration/contact-detail',detail(a,ids[1]),403);staff('registration/contact-detail',detail(c,ids[1]),403)
    staff('registration/contact-save',save(a,ids[0],2,'نام غیرمجاز'),403);staff('registration/contact-link',link(a,ra,None,ids[0]),403)
    check('CRM limited registration role reads only authorized identities and linked event history; mutations denied',True)
    projection=[api('registration/contact-detail',detail(a,ids[0])),api('registration/contact-detail',detail(c,ids[1]))]
    bp='Synthetic CRM ZIP restore 1405!'
    st,backup,h=request(src[0],path('maintenance/backup'),{'csrf':auth['X-CSRF-Token'],'username':cfg['admin_user'],'password':cfg['admin_password'],'backup_password':bp,'mode':'fresh'},extra={'Cookie':auth['Cookie']})
    assert st==200 and backup.startswith(b'SOKNA-SKB1\n') and sha(backup)==h['X-Backup-SHA256']
    assert restore_exercise(dest,request,fields,tablecount,root,check,backup,bp,expected_tables=33)
    _,restored,_,_=client(dest)
    assert projection==[restored('registration/contact-detail',detail(a,ids[0])),restored('registration/contact-detail',detail(c,ids[1]))] and history(restored)==before
    assert sha((root(dest[2])/'core/schema.sql').read_bytes())==inv['schema_sha256']
    check('CRM independent encrypted restore preserves identity, explicit relationships, ticket and ledger',True)
    return receipt|{'schema_sha256':inv['schema_sha256'],'independent_identity':True,'explicit_links':True,'acl':True,'historical_unchanged':True,'restored':True,'backup_sha256':sha(backup)}
