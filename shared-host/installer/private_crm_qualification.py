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
        if n in label_counts:
            require(expected.count('۳۱ جدول'.encode())==label_counts[n],'qualified label count '+n)
            expected=expected.replace('۳۱ جدول'.encode(),'۳۳ جدول'.encode())
        require(expected==files[n],'transport content mismatch '+n)
