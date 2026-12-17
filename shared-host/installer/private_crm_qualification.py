"""Offline owner CRM v7 qualification against independently accepted exact QA bytes.

No signing key, recovery secret or private ZIP is part of this source.  This is
an additional guard of the existing two factory stages, not a release authority.
New source/schema/transport identities require a new independent decision.
"""
import base64, hashlib, io, json, os, re, subprocess, zipfile
from pathlib import Path

COMMIT = '96c26c356b9a40a6c88025ba89f053cb7a10a8b1'
PINS = {
    'source-git-tree.txt': 'e32f173d7617cf9bebdaf8e05af5c25712924aa442d0c9576739852b5accecff',
    'PRIVATE-CRM-QUALIFICATION-INPUTS.json': '1a20b994efcdb3175960204b0efde5effa19e681681c6f26e3c79dc463285a8c',
    'zip-decision.json': '1d98c724ecc867c534f3d3ab0bb47d7d95ee7bb4aeb2ce0b67c1482bfecda8c8',
    'setup-crm-v3.zip': '7b9a49de1160dcb24b28c21b9b5b66463e80a7f65c5e00f6bcaf750138c28c0e',
    'owner-baseline.zip': '938a2e98ef20d82e03b043a6eb49eb2993710af5e0962129b9268d20596f0ce8',
}
SCHEMA = '51d3298691c9a52240f370dc54b8117e5ea769d82fdff54115688c40ec31d3d3'
TRUST = '09d894f98bbf4f8fdadbb1300243b5badcca22d18391bf4af330cbd0586d351c'
GUARD = b'<?php http_response_code(404); exit; __halt_compiler();\n'
DIFFERENCES = {'private/release-trust.pub', 'private/update-recovery.json'}
FACTORY_DELTA = {'shared-host/installer/build.py', 'shared-host/installer/package-zip.py'}

# Native QA identity is execution evidence, NOT an independent release decision.
# Only an independently reviewed decision's exact digest may activate this path.
V3_COMMIT = '909227defb563291169e295cf458d1a0fbc95d94'
V3_TREE = '2154c4ee951e27cfe3c6dab2dd6ea3b989ef05d0'
V3_PINS = {
    'source-git-tree.txt': '34a72269ad7f08385c77b39da3a7cdaf3be7468ad142221b9229f2521f2f95e9',
    'v3-native-evidence.zip': '3d1c12aa7ac291ba00fd8a3595a8091db1a83e02d924042985a65c8470bf0e15',
    'owner-baseline.zip': PINS['owner-baseline.zip'],
}
V3_PACKAGE_SHA = '8a8a9c6fd9d52667e026d2c4ae01829c26aa09fdf8860be45657de97902607e7'
V3_RECEIPT_SHA = '099d6d71310056ee4a992a07bd5491dcb440fb9acc1822bec415d84a79a30ad0'
V3_DECISION_SHA = 'f6eafae40b495f8e8f76f4f9cdeade94642780f62565437a9bb09be7e5c28d35'  # Independently accepted exact QA bytes, not production authority.

def sha(data): return hashlib.sha256(data).hexdigest()
def require(ok, message):
    if not ok: raise RuntimeError('private CRM qualification: ' + message)
def catalog(data): return {'bytes': len(data), 'sha256': sha(data)}
def unzip(raw):
    with zipfile.ZipFile(io.BytesIO(raw)) as z:
        names=z.namelist()
        require(z.testzip() is None and len(set(names))==len(names), 'archive integrity')
        return {n:z.read(n) for n in names}
def signed_zip(raw):
    outer=unzip(raw)
    def unguard(n):
        require(outer[n].startswith(GUARD), 'signed PHP guard')
        return outer[n][len(GUARD):]
    mraw=unguard('setup-package/manifest.php'); om=json.loads(mraw)
    signature=base64.b64decode(unguard('setup-package/manifest-sig.php'),validate=True)
    require(om['format']=='sokna-setup-zip-v3' and om['minimum_php_id']==80300, 'transport identity')
    require(set(outer)==set(om['files'])|{'setup-package/manifest.php','setup-package/manifest-sig.php'}, 'outer catalog')
    require(all(catalog(outer[n])==v for n,v in om['files'].items()), 'outer hashes')
    payload=unguard('setup-package/payload.php'); require(sha(payload)==om['inner_archive_sha256'],'payload identity')
    inner=unzip(payload); im=json.loads(inner['MANIFEST.json']); pk=inner['private/release-trust.pub']
    require(len(base64.b64decode(pk,validate=True))==32 and len(signature)==64,'public signing identity')
    # Use the same Sodium primitive as the existing installer, independently of generated PHP.
    v={'pk':pk.decode(),'message':base64.b64encode(b'sokna-setup-zip-v3\0'+mraw).decode(),'sig':base64.b64encode(signature).decode()}
    php="""$v=json_decode(stream_get_contents(STDIN),true,4,JSON_THROW_ON_ERROR);exit(sodium_crypto_sign_verify_detached(base64_decode($v['sig'],true),base64_decode($v['message'],true),base64_decode($v['pk'],true))?0:1);"""
    require(subprocess.run(['php','-r',php],input=json.dumps(v).encode(),capture_output=True).returncode==0,'Ed25519 signature')
    require(set(inner)==set(im['files'])|{'MANIFEST.json'}|{x+'/' for x in im['directories']},'inner catalog')
    require(all(catalog(inner[n])==v for n,v in im['files'].items()),'inner hashes')
    require(om['source_commit']==im['source_commit']==im['build_id'] and om['web_files']=={n[4:]:v for n,v in im['files'].items() if n.startswith('web/')},'inner/outer binding')
    return outer,om,inner,im

def qualify(source):
    if os.environ.get('SOKNA_FACTORY_CONTROL')=='versioned-v3':
        if os.environ.get('SOKNA_FACTORY_PRIVATE_COMMIT')==CONTROL_FIRST_COMMIT:
            return qualify_control_first(source)
        if os.environ.get('SOKNA_FACTORY_PRIVATE_COMMIT')==MAINTENANCE_COMMIT:
            return qualify_control_first(source,maintenance=True)
        return qualify_v3(source)
    require(__debug__, 'optimized Python forbidden')
    require(os.environ.get('SOKNA_FACTORY_OFFLINE')=='YES' and not os.environ.get('GITHUB_ACTIONS') and not os.environ.get('GITHUB_SHA') and not os.environ.get('SOKNA_FACTORY_QA_COMMIT'), 'offline owner-only environment')
    require(os.environ.get('SOKNA_FACTORY_PRIVATE_COMMIT')==COMMIT and os.environ.get('SOKNA_FACTORY_SCHEMA')=='allocation-crm-v7' and os.environ.get('SOKNA_FACTORY_CONTROL')=='versioned-v2' and os.environ.get('SOKNA_INSTALLER_FORMAT')=='standalone-v3','explicit qualified profile')
    require(os.environ.get('SOKNA_TRANSPORT_SOURCE_COMMIT',COMMIT)==COMMIT,'exact transport source')
    path=Path(os.environ['SOKNA_FACTORY_PRIVATE_CRM_DIR']);require(path.is_dir() and not path.is_symlink() and path.stat().st_mode&0o077==0,'private input directory')
    data={}
    for n,h in PINS.items():
        f=path/n;require(f.is_file() and not f.is_symlink(),'missing or linked input '+n)
        data[n]=f.read_bytes();require(sha(data[n])==h,'pinned independent input '+n)
    # Verify the original full source inventory, excluding only the two factory
    # entrypoint changes in this qualification.  The runtime and all transport
    # templates must still be byte-exact. The manifest is independently pinned.
    source=Path(source).resolve()
    for line in data['source-git-tree.txt'].decode().splitlines():
        meta,n=line.split('\t',1);mode,kind,digest=meta.split()
        if n in FACTORY_DELTA: continue
        p=source/n;require(kind=='blob' and p.is_file() and not p.is_symlink(),'source file '+n)
        b=p.read_bytes();require(hashlib.sha1(f'blob {len(b)}\0'.encode()+b).hexdigest()==digest,'source mismatch '+n)
    record=json.loads(data['PRIVATE-CRM-QUALIFICATION-INPUTS.json']);decision=json.loads(data['zip-decision.json'])
    require(record['classification']=='VERIFIED_PRIVATE_BUILD_QUALIFICATION_INPUTS_NOT_RELEASE_AUTHORIZATION' and record['last_verified_source_commit']==COMMIT and record['qa_run_id']=='49179503541' and record['workflow_acceptance_count']==58 and record['historical_source_references']==292 and record['production_authorized'] is False and record['private_release_authorized_by_this_record'] is False,'independent qualification scope')
    require(decision['classification']=='ZIP_INSTALLER_EXACT_QA_ACCEPTED_NOT_PRODUCTION' and decision['source_commit']==COMMIT and decision['run_id']=='49179503541' and decision['run_attempt']=='1' and decision['production_authorized'] is False and decision['checks']=={'mysql-8.0':561,'mariadb-10.6':563,'php84':1383} and decision['crm_v3_zip_sha256']==PINS['setup-crm-v3.zip'] and decision['crm_schema_sha256']==SCHEMA and decision['crm_schema_tables']==33 and decision['crm_schema_profile']=='allocation-crm-v7','exact independent QA decision')
    qa,qo,qi,qm=signed_zip(data['setup-crm-v3.zip']);_,_,oi,_=signed_zip(data['owner-baseline.zip'])
    require(qo['source_commit']==qo['transport_source_commit']==COMMIT and qo['schema_sha256']==SCHEMA and qo['schema_tables']==33 and qm['factory_profile']=='disposable-ci-v1' and qm['schema_profile']=='allocation-crm-v7' and qm['control_profile']=='versioned-v2','qualified QA product')
    require(sha(qi['private/core/schema.sql'])==SCHEMA and len(re.findall(rb'^CREATE TABLE ',qi['private/core/schema.sql'],re.M))==33,'exact CRM schema')
    pk=oi['private/release-trust.pub'];require(sha(base64.b64decode(pk,validate=True))==TRUST and pk.decode()==os.environ.get('SOKNA_UPDATE_PUBLIC_KEY') and pk!=qi['private/release-trust.pub'],'existing owner trust, not synthetic')
    return {'qa':qa,'outer':qo,'inner':qi,'manifest':qm,'owner_pk':pk,'owner_recovery':oi['private/update-recovery.json']}

def qualify_v3(source):
    require(__debug__, 'optimized Python forbidden')
    require(os.environ.get('SOKNA_FACTORY_OFFLINE')=='YES' and not any(os.environ.get(n) for n in ('GITHUB_ACTIONS','GITHUB_SHA','SOKNA_FACTORY_QA_COMMIT','SOKNA_FACTORY_LOCAL_QA_COMMIT')), 'offline owner-only environment')
    require(os.environ.get('SOKNA_FACTORY_PRIVATE_COMMIT')==V3_COMMIT and os.environ.get('SOKNA_FACTORY_SCHEMA')=='allocation-crm-v7' and os.environ.get('SOKNA_FACTORY_CONTROL')=='versioned-v3' and os.environ.get('SOKNA_INSTALLER_FORMAT')=='standalone-v3' and os.environ.get('SOKNA_TRANSPORT_SOURCE_COMMIT',V3_COMMIT)==V3_COMMIT,'explicit V3 source and profile')
    require(isinstance(V3_DECISION_SHA,str) and re.fullmatch(r'[a-f0-9]{64}',V3_DECISION_SHA), 'independent V3 decision not pinned')
    path=Path(os.environ['SOKNA_FACTORY_PRIVATE_CRM_DIR']);require(path.is_dir() and not path.is_symlink() and path.stat().st_mode&0o077==0,'private input directory')
    data={}
    for n,h in (V3_PINS|{'v3-decision.json':V3_DECISION_SHA}).items():
        f=path/n;require(f.is_file() and not f.is_symlink(),'missing or linked input '+n)
        data[n]=f.read_bytes();require(sha(data[n])==h,'pinned independent V3 input '+n)
    decision=json.loads(data['v3-decision.json'])
    require(decision=={'classification':'FRESH_CONTROL_V3_EXACT_QA_ACCEPTED_NOT_PRODUCTION','source_commit':V3_COMMIT,'source_tree':V3_TREE,'source_catalog_sha256':V3_PINS['source-git-tree.txt'],'artifact_id':16881609839,'artifact_sha256':V3_PINS['v3-native-evidence.zip'],'receipt_sha256':V3_RECEIPT_SHA,'package_sha256':V3_PACKAGE_SHA,'schema_sha256':SCHEMA,'schema_tables':33,'control_profile':'versioned-v3','production_authorized':False},'exact independent V3 QA decision')
    source=Path(source).resolve()
    delta=FACTORY_DELTA|{'shared-host/installer/private_crm_qualification.py'}
    for line in data['source-git-tree.txt'].decode().splitlines():
        meta,n=line.split('\t',1);mode,kind,digest=meta.split()
        require(kind=='blob' and mode in ('100644','100755') and not Path(n).is_absolute() and '..' not in Path(n).parts and re.fullmatch(r'[a-f0-9]{40}',digest),'source inventory entry')
        if n in delta:continue
        p=source/n;require(p.is_file() and p.resolve()==p and not p.is_symlink(),'source file '+n)
        b=p.read_bytes();require(hashlib.sha1(f'blob {len(b)}\0'.encode()+b).hexdigest()==digest,'source mismatch '+n)
    qa_files=unzip(data['v3-native-evidence.zip']);require(sha(qa_files['setup-v3.zip'])==V3_PACKAGE_SHA and sha(qa_files['receipt.json'])==V3_RECEIPT_SHA,'exact native evidence members')
    receipt=json.loads(qa_files['receipt.json']);require(receipt['classification']=='FRESH_CONTROL_V3_NATIVE_QA_PASS' and receipt['source_commit']==V3_COMMIT and receipt['package_sha256']==V3_PACKAGE_SHA and receipt['control_profile']=='versioned-v3' and receipt['schema_tables']==33 and receipt['error'] is None and receipt['production_authorized'] is False,'native V3 receipt')
    qa,qo,qi,qm=signed_zip(qa_files['setup-v3.zip']);_,_,oi,_=signed_zip(data['owner-baseline.zip'])
    require(qo['source_commit']==qo['transport_source_commit']==V3_COMMIT and qo['schema_sha256']==SCHEMA and qo['schema_tables']==33 and qo['control_profile']==qm['control_profile']=='versioned-v3' and qm['factory_profile']=='disposable-ci-v1' and qm['schema_profile']=='allocation-crm-v7','qualified native V3 product')
    require(sha(qi['private/core/schema.sql'])==SCHEMA and len(re.findall(rb'^CREATE TABLE ',qi['private/core/schema.sql'],re.M))==33 and json.loads(qi['private/control-state.json'])['format']==3 and json.loads(qi['private/control-baseline.json'])['format']==3,'exact V3 schema and control')
    pk=oi['private/release-trust.pub'];require(sha(base64.b64decode(pk,validate=True))==TRUST and pk.decode()==os.environ.get('SOKNA_UPDATE_PUBLIC_KEY') and pk!=qi['private/release-trust.pub'],'existing owner trust, not synthetic')
    return {'qa':qa,'outer':qo,'inner':qi,'manifest':qm,'owner_pk':pk,'owner_recovery':oi['private/update-recovery.json']}


# Both native engines tested the same synthetic package. Independent acceptance
# is deliberately a separate gate; no owner build until its exact digest is pinned.
CONTROL_FIRST_COMMIT = 'fe258e89cd8863e220e3883d89a7f63f69e640ee'
CONTROL_FIRST_TREE = 'f0c2a3b41a50e3e8d829fdba0b6d2506b0a62180'
CONTROL_FIRST_PACKAGE = '7ae274c70ae2bd2ffb19e421f2c718edc241ab1d05862d764cf5dae08b2a9167'
CONTROL_FIRST_CATALOG = 'c0c744935af57e50782ecf8c6bc46a972412c28e7f80d93311113a170c2786da'
CONTROL_FIRST_ENGINE = {
    'mysql': {'artifact_id':17058782672,'artifact_sha256':'6fa987a800540d2e12f2079380b80a20ae9d755b9f605e6ef252783c39999cf2','receipt_sha256':'905b41319de1b0be189eb599682ece2a0b70f5216918f18a7744182e49fcd3fb'},
    'mariadb': {'artifact_id':17058812818,'artifact_sha256':'9a4ecf862cafeb76ca8485d78f0ef0164d3118ddff455aed01d8ab951051fcf0','receipt_sha256':'4864b9f42933cd8db9eed84294cae13aba47defdfdb8a1c9e091bc1e7f9511c2'},
}
CONTROL_FIRST_DECISION_SHA = '3e2328f7e01f7b6e515742c3e74c958d9e3b244bceef266a71d1dd8f7c8982d5'  # Independently accepted exact QA bytes, not production authority.
CONTROL_FIRST_CHECKS = {
    'initial control rejects unknown grammar without modifying source',
    'single archive upload, start without second upload',
    'actual control-first two-migration update ready',
    'control stage prepare and probe precede all migration actions',
    'all original durable business rows preserved',
    'reduction uses one upload and one confirmation',
    'actual table count reduced and transferred value exact',
    'reduction preserves all durable business rows',
    'independent encrypted export binds exact reduced schema and recovery pin',
    'empty independent restore schema fingerprint matches actual reduced source',
    'actual independent restore retains ticket keyring and exact schema',
    'all durable original and transferred rows match independent restore',
    'all user identities retained with exact deliberate epoch rotation',
    'volatile session and reauth windows empty at independent destination',
    'no uncaught JavaScript errors',
    'exact synthetic package bytes unchanged',
}
# Fresh independent maintenance qualification. Preserve all earlier identities.
MAINTENANCE_COMMIT = '1c58c72180a030fe7779c0b25248f85285390c1e'
MAINTENANCE_TREE = '118255798d671553f8d3c5b571a2284134abea9a'
MAINTENANCE_PACKAGE = '3060abf067550775fa36dbd6a7b957d613cf7562c21dd8bb0131ef11b7152805'
MAINTENANCE_CATALOG = '2e1db9b8316af230eeea190ca5776fb0c5230bce6dba8f1fdd1b961f63095c68'
MAINTENANCE_ENGINE = {'mysql': {'artifact_id': 17066316217, 'artifact_sha256': '133fb83a464a85d991622930a0a028fe0f5e9995fc3136343cc64bb67e68f452', 'receipt_sha256': '590221c99ac65f171e1e3ffe9322dfbbad09f97a88b99225e1a9ba02bf79730b'}, 'mariadb': {'artifact_id': 17066521372, 'artifact_sha256': 'a1a5783a3134a271a02e0f09cc1fe1cc18a2e358f1ccd399248698540823d8fb', 'receipt_sha256': 'c57f65dd79d76c5204f326d7342ffc4dfbe9b8689abbfc68f9b489e640b30ee6'}}
MAINTENANCE_DECISION_SHA = 'a9effa2da2d8a672fef18d8896376224b0dcbdfd2b51c7b0d67d97b9f8df9d77'  # Independently accepted exact QA bytes, not production authority.
MAINTENANCE_CHECKS = {'ordinary manager cookie cannot authorize independent maintenance', 'actual encrypted emergency download with broken control', 'standalone control automatically selects signed successor', 'emergency export reuses independent session', 'authenticated request triggers automatic verified backup', 'compatible control rollback preserves high water and durable data', 'ordinary manager sees selected maintenance control identity', 'independent one-time login grants actual automatic routine', 'independent support report safe during control corruption'}

def qualify_control_first(source,maintenance=False):
    commit,tree,package,source_catalog,engines,decision_sha=(MAINTENANCE_COMMIT,MAINTENANCE_TREE,MAINTENANCE_PACKAGE,MAINTENANCE_CATALOG,MAINTENANCE_ENGINE,MAINTENANCE_DECISION_SHA) if maintenance else (CONTROL_FIRST_COMMIT,CONTROL_FIRST_TREE,CONTROL_FIRST_PACKAGE,CONTROL_FIRST_CATALOG,CONTROL_FIRST_ENGINE,CONTROL_FIRST_DECISION_SHA)
    archive_prefix='maintenance' if maintenance else 'control-first'
    decision_file=archive_prefix+'-decision.json'
    classification='FRESH_CONTROL_V3_INDEPENDENT_MAINTENANCE_EXACT_QA_ACCEPTED_NOT_PRODUCTION' if maintenance else 'FRESH_CONTROL_V3_CONTROL_FIRST_EXACT_QA_ACCEPTED_NOT_PRODUCTION'
    run_id=49943273475 if maintenance else 49927072374
    required_checks=CONTROL_FIRST_CHECKS|MAINTENANCE_CHECKS if maintenance else CONTROL_FIRST_CHECKS
    catalog_count,check_count,anchor_blob=(614,73,'63b1cc2b8ae2acb104e5633f13a0fdb8da945f10') if maintenance else (613,64,'e1850f2812180e92d26cd887c7111189c822ed32')
    visual_names={'fresh-installed.png','routine-ready.png','routine-confirm.png','routine-complete.png','routine-reduced.png'}
    if maintenance:visual_names|={'independent-login.png','independent-ready.png','independent-engine-updated.png','independent-fallback.png'}
    require(__debug__, 'optimized Python forbidden')
    require(os.environ.get('SOKNA_FACTORY_OFFLINE')=='YES' and not any(os.environ.get(n) for n in ('GITHUB_ACTIONS','GITHUB_SHA','SOKNA_FACTORY_QA_COMMIT','SOKNA_FACTORY_LOCAL_QA_COMMIT')), 'offline owner-only environment')
    require(os.environ.get('SOKNA_FACTORY_PRIVATE_COMMIT')==commit and os.environ.get('SOKNA_FACTORY_SCHEMA')=='allocation-crm-v7' and os.environ.get('SOKNA_FACTORY_CONTROL')=='versioned-v3' and os.environ.get('SOKNA_INSTALLER_FORMAT')=='standalone-v3' and os.environ.get('SOKNA_TRANSPORT_SOURCE_COMMIT',commit)==commit,'explicit control-first source and profile')
    require(isinstance(decision_sha,str) and re.fullmatch(r'[a-f0-9]{64}',decision_sha),'independent control-first decision not pinned')
    root=Path(os.environ['SOKNA_FACTORY_PRIVATE_CRM_DIR'])
    require(root.is_dir() and not root.is_symlink() and root.stat().st_mode&0o077==0,'private input directory')
    pins={'source-git-tree.txt':source_catalog,'owner-baseline.zip':PINS['owner-baseline.zip'],decision_file:decision_sha}
    pins.update({f'{archive_prefix}-{engine}.zip':v['artifact_sha256'] for engine,v in engines.items()})
    data={}
    for n,h in pins.items():
        p=root/n
        require(p.is_file() and not p.is_symlink(),'missing or linked input '+n)
        data[n]=p.read_bytes();require(sha(data[n])==h,'pinned control-first input '+n)
    expected={'classification':classification,'source_commit':commit,'source_tree':tree,'source_catalog_sha256':source_catalog,'run_id':run_id,'package_sha256':package,'schema_sha256':SCHEMA,'schema_tables':33,'control_profile':'versioned-v3','engines':engines,'production_authorized':False}
    require(json.loads(data[decision_file])==expected,'exact independent control-first QA decision')
    source=Path(source).resolve()
    delta=FACTORY_DELTA|{'shared-host/installer/private_crm_qualification.py'}
    seen=set()
    for line in data['source-git-tree.txt'].decode().splitlines():
        meta,n=line.split('\t',1);mode,kind,digest=meta.split()
        require(n not in seen and kind=='blob' and mode in ('100644','100755') and not Path(n).is_absolute() and '..' not in Path(n).parts and re.fullmatch(r'[a-f0-9]{40}',digest),'source inventory entry')
        seen.add(n)
        if n in delta:continue
        p=source/n;require(p.is_file() and p.resolve()==p and not p.is_symlink(),'source file '+n)
        b=p.read_bytes();require(hashlib.sha1(f'blob {len(b)}\0'.encode()+b).hexdigest()==digest,'source mismatch '+n)
    require(len(seen)==catalog_count,'complete source catalog')
    raw=None
    for engine,pin in engines.items():
        f=unzip(data[f'{archive_prefix}-{engine}.zip'])
        require(sha(f['setup-v3.zip'])==package and sha(f['receipt.json'])==pin['receipt_sha256'],'exact native evidence members '+engine)
        if raw is not None:require(raw==f['setup-v3.zip'],'same exact installer on both engines')
        raw=f['setup-v3.zip']
        receipt=json.loads(f['receipt.json']);checks=receipt['checks'];runtime=receipt['runtime']
        require(receipt['classification']=='FRESH_CONTROL_V3_NATIVE_QA_PASS' and receipt['source_commit']==commit and receipt['package_sha256']==package and receipt['control_profile']=='versioned-v3' and receipt['schema_tables']==33 and receipt['engine']==engine and receipt['error'] is None and receipt['production_authorized'] is False,'native exact receipt '+engine)
        require(runtime['sapi']=='litespeed' and re.fullmatch(r'8\.3\.[0-9]+',runtime['php']) and 'litespeed' in runtime['server'].lower(),'native PHP runtime '+engine)
        require(isinstance(checks,list) and len(checks)==len(set(checks))==check_count and required_checks<=set(checks),'complete semantic checks '+engine)
        rec=receipt['recovery_evidence'];require(isinstance(rec,dict) and set(rec)=={'schema','source_sha256','sha256'} and rec['schema']=='59b022b5659a094df7b0edd3acc897e0ad416deae97b2678ea295886c13f57af' and all(re.fullmatch(r'[a-f0-9]{64}',v) for v in rec.values()),'actual independent recovery '+engine)
        visuals=receipt['visual'];require(len(visuals)==len(visual_names) and {v['name'] for v in visuals}==visual_names and all(sha(f[v['name']])==v['sha256'] for v in visuals),'exact browser evidence '+engine)
    qa,qo,qi,qm=signed_zip(raw);_,_,oi,_=signed_zip(data['owner-baseline.zip'])
    require(qo['source_commit']==qo['transport_source_commit']==commit and qo['schema_sha256']==SCHEMA and qo['schema_tables']==33 and qo['control_profile']==qm['control_profile']=='versioned-v3' and qm['factory_profile']=='disposable-ci-v1' and qm['schema_profile']=='allocation-crm-v7','qualified native control-first product')
    require(sha(qi['private/core/schema.sql'])==SCHEMA and len(re.findall(rb'^CREATE TABLE ',qi['private/core/schema.sql'],re.M))==33 and json.loads(qi['private/control-state.json'])['format']==3 and json.loads(qi['private/control-baseline.json'])['format']==3,'exact schema and control')
    anchor=qi['private/control/ControlAnchor.php'];require(hashlib.sha1(f'blob {len(anchor)}\0'.encode()+anchor).hexdigest()==anchor_blob and b'COMBINED_PRE_CONTROL_ABI=1' in anchor,'exact immutable control-first anchor')
    if maintenance:
        require(b'function rescueSession(' in anchor and b'RESCUE_SESSION_ABI=1' in qi['private/control/Dispatch.php'] and b'function requestDue(' in qi['private/core/BackupWorker.php'] and b'rescueRoutine' in qi['web/update.php'],'independent maintenance and request-driven recovery ABI')
    pk=oi['private/release-trust.pub'];require(sha(base64.b64decode(pk,validate=True))==TRUST and pk.decode()==os.environ.get('SOKNA_UPDATE_PUBLIC_KEY') and pk!=qi['private/release-trust.pub'],'existing owner trust, not synthetic')
    return {'qa':qa,'outer':qo,'inner':qi,'manifest':qm,'owner_pk':pk,'owner_recovery':oi['private/update-recovery.json']}

def verify_payload(q, manifest, read):
    m=q['manifest']; require({k:v for k,v in manifest.items() if k not in ('files','status','factory_profile')}=={k:v for k,v in m.items() if k not in ('files','status','factory_profile')},'inner identity')
    require(manifest['factory_profile']=='owner-private-test-v1' and manifest['status']=='PRIVATE_INTEGRATED_TEST_INSTALL_NOT_PRODUCTION','private non-production classification')
    require(set(manifest['files'])==set(m['files']) and all(manifest['files'][n]==m['files'][n] for n in m['files'] if n not in DIFFERENCES),'exact accepted payload composition')
    require(all(catalog(read(n))==v for n,v in manifest['files'].items()),'payload hashes')
    require(read('private/release-trust.pub')==q['owner_pk'] and json.loads(read('private/update-recovery.json'))==json.loads(q['owner_recovery']),'existing owner trust and recovery verifier')

def verify_transport(q,files,manifest):
    om=q['outer']; old=q['qa'];new=manifest
    require({k:v for k,v in new.items() if k not in ('files','inner_archive_sha256','setup_revision')}=={k:v for k,v in om.items() if k not in ('files','inner_archive_sha256','setup_revision')},'outer identity')
    require(set(files)==set(om['files']),'outer composition')
    substitutions={
        'setup.php':[(q['inner']['private/release-trust.pub'],q['owner_pk']),(om['setup_revision'].encode(),new['setup_revision'].encode())],
        'setup-engine.php':[(q['inner']['private/release-trust.pub'],q['owner_pk']),(om['inner_archive_sha256'].encode(),new['inner_archive_sha256'].encode()),(om['setup_revision'].encode(),new['setup_revision'].encode())],
        'setup-assets/setup.js':[(om['setup_revision'].encode(),new['setup_revision'].encode())],
    }
    for n in files:
        if n=='setup-package/payload.php':continue
        expected=old[n]
        for a,b in substitutions.get(n,[]):
            require(a in expected,'missing allowed substitution '+n);expected=expected.replace(a,b)
        # Permit only the exact Persian table-count correction in the four
        # signed presentation files; never permit other transport content drift.
        label_counts={'INSTALL-FA.txt':1,'guide.php':1,'setup-assets/setup.js':2,'setup.php':1}
        if q['manifest']['control_profile']=='versioned-v2' and n in label_counts:
            require(expected.count('۳۱ جدول'.encode())==label_counts[n],'qualified label count '+n)
            expected=expected.replace('۳۱ جدول'.encode(),'۳۳ جدول'.encode())
        require(expected==files[n],'transport content mismatch '+n)
