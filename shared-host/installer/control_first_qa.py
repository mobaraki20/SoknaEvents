"""Disposable control-first bundle fixture for the existing native installer QA.
No private key or private input is accepted by this test."""
import hashlib,json,os,subprocess
from pathlib import Path

HERE=Path(__file__).resolve().parent
UPDATE=HERE.parent/'update'
FORMAT='sokna-events-extension-evolution-v10-fixture'

SESSION_DDL="SET NAMES utf8mb4 COLLATE utf8mb4_bin; SET SESSION sql_mode='STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO'; "
def install_schema(d,schema,port,db,engine):
    assert db in ('sz_control3_plan','sz_control3_restore') and engine in ('mysql','mariadb')
    php=r'''$dir=$argv[1];require $dir.'/TransactionCore.php';require $dir.'/Installer.php';$schema=stream_get_contents(STDIN);$p=\SoknaEvents\Install\Installer::connectSchema(['db_host'=>'127.0.0.1','db_port'=>$argv[2],'db_name'=>$argv[3],'db_user'=>'sz_qa','db_password'=>'disposable-ci-only'],$schema,hash('sha256',$schema));$method=new ReflectionMethod(\SoknaEvents\Install\Installer::class,'statements');foreach($method->invoke(null,$schema,$argv[4]) as $sql)$p->exec($sql);'''
    subprocess.run(['php8.3','-r',php,str(d/'core'),str(port),db,engine],input=schema,check=True)

def diagnose_schema(sql,a,b):
    import difflib,re
    tables=lambda n:sql(f"SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA='{n}' ORDER BY TABLE_NAME").splitlines()
    print('schema catalog differences',sorted(set(tables(a))^set(tables(b))),flush=True)
    for t in sorted(set(tables(a))&set(tables(b))):
        x=re.sub(r' AUTO_INCREMENT=[0-9]+(?= |$)','',sql(f'SHOW CREATE TABLE `{a}`.`{t}`'))
        y=re.sub(r' AUTO_INCREMENT=[0-9]+(?= |$)','',sql(f'SHOW CREATE TABLE `{b}`.`{t}`'))
        if x!=y:print('DDL difference '+t+' '+repr(list(difflib.unified_diff(x.split('\\n'),y.split('\\n')))[:20]),flush=True)

def sha(b):return hashlib.sha256(b).hexdigest()
def fixture(d,key,inner,root,sql,check,engine,db_port,db):
    assert os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('SOKNA_DISPOSABLE_DB')=='YES'
    assert engine in ('mysql','mariadb') and db=='sz_control3_nested'
    assert key.read_bytes()[:32]==hashlib.sha256(('sokna-zip-disposable-fixture-v1:'+os.environ['GITHUB_SHA']).encode()).digest()
    run=lambda *a,**kw:subprocess.check_output([str(x) for x in a],**kw)
    source=(d/'core/schema.sql').read_bytes(); assert source==inner['private/core/schema.sql']
    shadow='sz_control3_plan'
    sql("CREATE DATABASE "+shadow+" CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;GRANT ALL ON "+shadow+".* TO 'sz_qa'@'%';")
    install_schema(d,source,db_port,shadow,engine)
    fp_code=r'''require $argv[1];$p=new PDO('mysql:host=127.0.0.1;port='.$argv[2].';dbname='.$argv[3],'sz_qa','disposable-ci-only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);echo \SoknaEvents\Update\MigrationJournal::fingerprint($p);'''
    def fingerprint(name):return run('php8.3','-r',fp_code,UPDATE/'MigrationJournal.php',db_port,name).decode()
    origin_fp=fingerprint(db)
    if fingerprint(shadow)!=origin_fp:
        diagnose_schema(sql,db,shadow)
    check('factory shadow exact source fingerprint',fingerprint(shadow)==origin_fp)
    core=d/'core';candidate=d/'candidate-control';candidate.mkdir()
    for n in ('Dispatch.php','FixedGate.php','MigrationJournal.php','Slots.php'):(candidate/n).write_bytes(inner['private/control/'+n])
    j=candidate/'MigrationJournal.php';raw=j.read_text();assert raw.count('sokna-events-extension-evolution-v9')==1;j.write_text(raw.replace('sokna-events-extension-evolution-v9',FORMAT))
    # The next grammar identifier is deliberately unknown to the initial control;
    # semantics remain the reviewed restricted extension-table contract.
    children=[];prior='baseline';schema=source
    for i,table in enumerate(('ext_first','ext_second'),1):
        ddl=f'CREATE TABLE {table} (id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY, memo VARCHAR(40) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin'
        target=schema.rstrip()+b'\n\n'+ddl.encode()+b';\n';before=fingerprint(shadow);sql('USE '+shadow+';'+SESSION_DDL+ddl);after=fingerprint(shadow)
        plan={'format':FORMAT,'product':'sokna-events','from':sha(schema),'to':sha(target),'steps':[{'before':before,'after':after,'sql':ddl,'transfers':[]}]}
        p=d/f'plan{i}.json';p.write_text(json.dumps(plan,separators=(',',':')));(core/'schema.sql').write_bytes(target)
        rel=f'qa-control-first-{i}';child=d/f'child{i}.zip';run('php8.3',UPDATE/'build-code.php',core,prior,rel,str(i),key,child,p,env=os.environ|{'SOKNA_COMPONENT_ROOT':str(d)});children.append(child);prior=rel;schema=target
    state=json.loads((root/'control-state.json').read_text());app=json.loads((root/'release-state.json').read_text());assert state['sequence']==0 and app['current']=='baseline' and app['schema']==sha(source)
    origins=d/'origins.json';origins.write_text(json.dumps([{'predecessor':state['active'],'schema':sha(source),'release':'baseline','db':origin_fp}],separators=(',',':')))
    control=d/'control.zip';run('php8.3',UPDATE/'build-control.php','--protocol-v3',candidate,'1',origins,key,control)
    bundle=d/'combined.zip';run('php8.3',UPDATE/'build-code.php','--bundle',prior,sha(schema),'2',key,bundle,*children,env=os.environ|{'SOKNA_BUNDLE_CONTROL_ZIP':str(control),'SOKNA_BUNDLE_CONTROL_ORDER':'before'})
    return bundle,children[0],fingerprint(shadow),fingerprint,origin_fp


def project(sql,db,extensions=False,restore=False):
    # Hash only actual durable row values, not credentials or rows in the receipt.
    tables=sql(f"SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA='{db}' ORDER BY TABLE_NAME").splitlines()
    result={}
    for t in tables:
        if t in ('login_windows','iam_reauth_window') or (not extensions and t.startswith('ext_')):continue
        assert t.replace('_','').isalnum()
        cols=sql(f"SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='{db}' AND TABLE_NAME='{t}' AND EXTRA NOT LIKE '%GENERATED%' ORDER BY ORDINAL_POSITION").splitlines()
        assert all(c.replace('_','').isalnum() for c in cols)
        if restore and t=='users':cols=[c for c in cols if c!='auth_epoch']
        expr=','.join(f"IF(`{c}` IS NULL,'NULL',CONCAT('V:',HEX(CAST(`{c}` AS BINARY))))" for c in cols)
        rows=sorted(sql(f'SELECT {expr} FROM `{db}`.`{t}`').splitlines());result[t]={'rows':len(rows),'sha256':sha('\n'.join(rows).encode())}
    return result

def reduce_fixture(d,key,sql,check,fingerprint,engine):
    assert os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('SOKNA_DISPOSABLE_DB')=='YES'
    db='sz_control3_nested';shadow='sz_control3_plan';source=(d/'core/schema.sql').read_bytes()
    sql("INSERT INTO "+db+".ext_first VALUES('00000000-0000-4000-8000-000000000001','retained annotation')")
    before=fingerprint(shadow);check('reduction source exact engine fingerprint',fingerprint(db)==before)
    target=b'\n'.join(x for x in source.splitlines() if not x.startswith(b'CREATE TABLE ext_first '))+b'\n'
    ddl='DROP TABLE ext_first';sql('USE '+shadow+';'+SESSION_DDL+ddl);after=fingerprint(shadow)
    plan={'format':FORMAT,'product':'sokna-events','from':sha(source),'to':sha(target),'steps':[{'before':before,'after':after,'sql':ddl,'transfers':[{'table':'ext_second','columns':{'id':'id','memo':'memo'}}]}]}
    p=d/'reduce-plan.json';p.write_text(json.dumps(plan,separators=(',',':')));(d/'core/schema.sql').write_bytes(target)
    out=d/'reduce.zip';subprocess.run(['php8.3',str(UPDATE/'build-code.php'),str(d/'core'),'qa-control-first-2','qa-control-first-reduced','3',str(key),str(out),str(p)],env=os.environ|{'SOKNA_COMPONENT_ROOT':str(d)},check=True)
    return out,after,target


def recovery_roundtrip(d,root,sql,check,engine,fingerprint,target,fixture_key_zip):
    import secrets,zipfile
    assert os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('SOKNA_DISPOSABLE_DB')=='YES'
    db='sz_control3_nested';dest='sz_control3_restore';assert root.name.startswith('sokna-events-private-')
    # The existing independent emergency/export and restore primitives run in
    # the actual disposable LSAPI PHP 8.3 environment, in separate processes.
    # No key or backup is added to the artifact.
    with zipfile.ZipFile(fixture_key_zip) as z:recovery=z.read('update-recovery-key.txt').decode()
    assert recovery==hashlib.sha256(('sokna-events-disposable-ci-v1:recovery:'+os.environ['GITHUB_SHA']).encode()).hexdigest()
    password=secrets.token_urlsafe(32)+'Aa1!';container='sokna-ls-web';rootpath='/var/www/vhosts/localhost/'+root.name;work='/tmp/sokna-control-first-recovery'
    def docker(*a,**kw):return subprocess.check_output(['docker',*map(str,a)],**kw)
    docker('exec',container,'mkdir','-m','700',work)
    guard="if(PHP_SAPI!=='cli'||getenv('SOKNA_DISPOSABLE_DB')!=='YES'||getenv('GITHUB_ACTIONS')!=='true')throw new RuntimeException('fixture only');"
    def invoke(name,code,payload):
        f=d/name;f.write_text('<?php declare(strict_types=1);'+guard+code)
        docker('cp',f,container+':'+work+'/'+name)
        return json.loads(docker('exec','-i','-e','GITHUB_ACTIONS=true','-e','SOKNA_DISPOSABLE_DB=YES',container,'/usr/local/lsws/lsphp83/bin/php',work+'/'+name,rootpath,work,input=json.dumps(payload).encode()))
    try:
        exp=r'''$root=$argv[1];$work=$argv[2];$v=json_decode(stream_get_contents(STDIN),true,4,JSON_THROW_ON_ERROR);require $root.'/control/ControlAnchor.php';$cfg=json_decode(file_get_contents($root.'/config.json'),true);$a=new \SoknaEvents\Update\ControlAnchor($root);$a->authorize($v['recovery'],$cfg['origin'],$cfg['prefix']);require $root.'/control/EmergencyExport.php';$x=\SoknaEvents\Update\EmergencyExport::export($root,$v['password'],'post-migration');if(!copy($x['path'],$work.'/backup.skb'))throw new RuntimeException('fixture export');chmod($work.'/backup.skb',0600);\SoknaEvents\Recovery\Maintenance::clean($x['work']);echo json_encode(['schema'=>$x['schema'],'source_sha256'=>$x['source_sha256'],'sha256'=>$x['sha256']]);'''
        pin=json.loads((root/'post-migration-recovery.json').read_text());ex=invoke('export.php',exp,{'recovery':recovery,'password':password});check('independent encrypted export binds exact reduced schema and recovery pin',ex['schema']==sha(target) and ex['source_sha256']==pin['recovery']['sha256'])
        sql("CREATE DATABASE "+dest+" CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;GRANT ALL ON "+dest+".* TO 'sz_qa'@'%';")
        install_schema(d,target,os.environ['SOKNA_LS_DB_PORT'],dest,engine)
        check('empty independent restore schema fingerprint matches actual reduced source',fingerprint(dest)==fingerprint(db))
        restore=r'''$root=$argv[1];$work=$argv[2];$v=json_decode(stream_get_contents(STDIN),true,4,JSON_THROW_ON_ERROR);require $root.'/control/ControlAnchor.php';$a=new \SoknaEvents\Update\ControlAnchor($root);require $a->activeDir().'/Slots.php';$slots=new \SoknaEvents\Update\Slots($root);$core=$slots->activeCore();require $core.'/TransactionCore.php';require $core.'/Installer.php';require $core.'/Maintenance.php';$cfg=json_decode(file_get_contents($root.'/config.json'),true);$schema=file_get_contents($core.'/schema.sql');$cfg['db']['db_name']='sz_control3_restore';$p=\SoknaEvents\Install\Installer::connectSchema($cfg['db'],$schema,hash('sha256',$schema));mkdir($work.'/media',0700);\SoknaEvents\Recovery\maintenance_secure_backup_decrypt_file($work.'/backup.skb',$work.'/plain.zip',$v['password']);$keys=\SoknaEvents\Recovery\BusinessSnapshot::restoreEmpty($p,$work.'/media',$work.'/plain.zip',$schema,$cfg['release']);echo json_encode(['keyring_equal'=>$keys===$cfg['keys'],'schema'=>hash('sha256',$schema)]);'''
        rr=invoke('restore.php',restore,{'password':password});check('actual independent restore retains ticket keyring and exact schema',rr['keyring_equal'] and rr['schema']==sha(target))
        check('all durable original and transferred rows match independent restore',project(sql,db,extensions=True,restore=True)==project(sql,dest,extensions=True,restore=True))
        def epochs(n):return dict(x.split('\t') for x in sql(f'SELECT id,auth_epoch FROM `{n}`.users ORDER BY id').splitlines())
        a,b=epochs(db),epochs(dest);check('all user identities retained with exact deliberate epoch rotation',a.keys()==b.keys() and all(int(b[k])==int(a[k])+(0 if k=='00000000-0000-4000-8000-ffffffffffff' else 1) for k in a))
        check('volatile session and reauth windows empty at independent destination',all(int(sql(f'SELECT COUNT(*) FROM `{dest}`.`{t}`'))==0 for t in ('login_windows','iam_reauth_window')))
        return ex
    finally:
        docker('exec',container,'rm','-rf',work)
