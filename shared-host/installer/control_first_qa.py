"""Disposable control-first bundle fixture for the existing native installer QA.
No private key or private input is accepted by this test."""
import hashlib,json,os,subprocess
from pathlib import Path

HERE=Path(__file__).resolve().parent
UPDATE=HERE.parent/'update'
FORMAT='sokna-events-extension-evolution-v10-fixture'

def sha(b):return hashlib.sha256(b).hexdigest()
def fixture(d,key,inner,root,sql,check,engine,db_port,db):
    assert os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('SOKNA_DISPOSABLE_DB')=='YES'
    assert engine in ('mysql','mariadb') and db=='sz_control3_nested'
    assert key.read_bytes()[:32]==hashlib.sha256(('sokna-zip-disposable-fixture-v1:'+os.environ['GITHUB_SHA']).encode()).digest()
    run=lambda *a,**kw:subprocess.check_output([str(x) for x in a],**kw)
    source=(d/'core/schema.sql').read_bytes(); assert source==inner['private/core/schema.sql']
    shadow='sz_control3_plan'
    sql("CREATE DATABASE "+shadow+" CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;GRANT ALL ON "+shadow+".* TO 'sz_qa'@'%';")
    marker='-- SOKNA_ENGINE_'+engine.upper()+': '
    selected='\n'.join(x.removeprefix(marker) if x.startswith(marker) else x for x in source.decode().splitlines() if not x.startswith('-- SOKNA_ENGINE_') or x.startswith(marker))
    sql('USE '+shadow+';\n'+selected)
    fp_code=r'''require $argv[1];$p=new PDO('mysql:host=127.0.0.1;port='.$argv[2].';dbname='.$argv[3],'sz_qa','disposable-ci-only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);echo \SoknaEvents\Update\MigrationJournal::fingerprint($p);'''
    def fingerprint(name):return run('php8.3','-r',fp_code,UPDATE/'MigrationJournal.php',db_port,name).decode()
    origin_fp=fingerprint(db);check('factory shadow exact source fingerprint',fingerprint(shadow)==origin_fp)
    core=d/'core';candidate=d/'candidate-control';candidate.mkdir()
    for n in ('Dispatch.php','FixedGate.php','MigrationJournal.php','Slots.php'):(candidate/n).write_bytes(inner['private/control/'+n])
    j=candidate/'MigrationJournal.php';raw=j.read_text();assert raw.count('sokna-events-extension-evolution-v9')==1;j.write_text(raw.replace('sokna-events-extension-evolution-v9',FORMAT))
    # The next grammar identifier is deliberately unknown to the initial control;
    # semantics remain the reviewed restricted extension-table contract.
    children=[];prior='baseline';schema=source
    for i,table in enumerate(('ext_first','ext_second'),1):
        ddl=f'CREATE TABLE {table} (id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY, memo VARCHAR(40) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin'
        target=schema.rstrip()+b'\n\n'+ddl.encode()+b';\n';before=fingerprint(shadow);sql('USE '+shadow+';'+ddl);after=fingerprint(shadow)
        plan={'format':FORMAT,'product':'sokna-events','from':sha(schema),'to':sha(target),'steps':[{'before':before,'after':after,'sql':ddl,'transfers':[]}]}
        p=d/f'plan{i}.json';p.write_text(json.dumps(plan,separators=(',',':')));(core/'schema.sql').write_bytes(target)
        rel=f'qa-control-first-{i}';child=d/f'child{i}.zip';run('php8.3',UPDATE/'build-code.php',core,prior,rel,str(i),key,child,p,env=os.environ|{'SOKNA_COMPONENT_ROOT':str(d)});children.append(child);prior=rel;schema=target
    state=json.loads((root/'control-state.json').read_text());app=json.loads((root/'release-state.json').read_text());assert state['sequence']==0 and app['current']=='baseline' and app['schema']==sha(source)
    origins=d/'origins.json';origins.write_text(json.dumps([{'predecessor':state['active'],'schema':sha(source),'release':'baseline','db':origin_fp}],separators=(',',':')))
    control=d/'control.zip';run('php8.3',UPDATE/'build-control.php','--protocol-v3',candidate,'1',origins,key,control)
    bundle=d/'combined.zip';run('php8.3',UPDATE/'build-code.php','--bundle',prior,sha(schema),'2',key,bundle,*children,env=os.environ|{'SOKNA_BUNDLE_CONTROL_ZIP':str(control),'SOKNA_BUNDLE_CONTROL_ORDER':'before'})
    return bundle,children[0],fingerprint(shadow),fingerprint,origin_fp


def project(sql,db):
    # Hash only actual durable row values, not credentials or rows in the receipt.
    tables=sql(f"SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA='{db}' ORDER BY TABLE_NAME").splitlines()
    result={}
    for t in tables:
        if t in ('login_windows','iam_reauth_window') or t.startswith('ext_'):continue
        assert t.replace('_','').isalnum()
        cols=sql(f"SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='{db}' AND TABLE_NAME='{t}' AND EXTRA NOT LIKE '%GENERATED%' ORDER BY ORDINAL_POSITION").splitlines()
        assert all(c.replace('_','').isalnum() for c in cols)
        expr=','.join(f"IF(`{c}` IS NULL,'NULL',CONCAT('V:',HEX(CAST(`{c}` AS BINARY))))" for c in cols)
        rows=sorted(sql(f'SELECT {expr} FROM `{db}`.`{t}`').splitlines());result[t]={'rows':len(rows),'sha256':sha('\n'.join(rows).encode())}
    return result
