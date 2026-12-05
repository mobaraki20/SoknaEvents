#!/usr/bin/env python3
"""Disposable integration: authenticated fixed Dispatch, signed plan, new-slot
publication and independent rescue. Prior fixed generation is not overwritten.
The old package input must be a synthetic build or a privately extracted, verified
baseline archive. Verify manifest and fixed hashes before replacing gates in a
temporary unpacked copy; never use real credentials. No provider calls; no production authorization.
"""
import hashlib,json,os,shutil,subprocess,sys,tempfile,zipfile
from pathlib import Path
if os.environ.get('GITHUB_ACTIONS')!='true' or os.environ.get('SOKNA_DISPOSABLE_DB')!='YES':raise RuntimeError('disposable only')
old_zip,new28_zip,new31_zip,signer,output=map(Path,sys.argv[1:])
for p in (old_zip,new28_zip,new31_zip,signer,output):
 if not p.is_absolute():raise RuntimeError('absolute fixture paths')
base=Path(__file__).resolve().parents[2];driver=base/'shared-host/seating/fixed-upgrade-fixture.php';factory=base/'shared-host/update/build-code.php'
checks=[];password='Synthetic independent recovery 1405!'
def check(n,v):
 if not v:raise AssertionError(n)
 checks.append(n);print('PASS '+n,flush=True)
def sha(b):return hashlib.sha256(b).hexdigest()
def run(*args,env=None):return subprocess.check_output(['php',*map(str,args)],env=env,text=True).strip()
def call(op,root,*args):return json.loads(run(driver,op,root,*args))
def unpack(z,path):
 with zipfile.ZipFile(z) as f:
  m=json.loads(f.read('MANIFEST.json'))
  for n,s in m['files'].items():
   b=f.read(n);assert len(b)==s['bytes'] and sha(b)==s['sha256']
   assert n.startswith(('private/','web/')) and '..' not in Path(n).parts
   p=path/n;p.parent.mkdir(parents=True,exist_ok=True);p.write_bytes(b);p.chmod(0o600)
  for n in m.get('directories',[]):(path/n).mkdir(parents=True,exist_ok=True)
 for p in (path/'private').rglob('*'):
  if p.is_dir():p.chmod(0o700)
 root=path/'private';root.chmod(0o700)
 return root,m
# All token gates and trust in this disposable copy use synthetic material.
# Code manifests, rescue, old fixed and versioned files remain byte-for-byte unchanged.
with tempfile.TemporaryDirectory(prefix='sokna-fixed-upgrade-') as name:
 w=Path(name);old,om=unpack(old_zip,w/'old');ref,rm=unpack(new28_zip,w/'reference');dest,dm=unpack(new28_zip,w/'destination');target,tm=unpack(new31_zip,w/'candidate');restore,_=unpack(new31_zip,w/'restore')
 fixed_names=['Slots.php','MigrationJournal.php','Dispatch.php','FixedGate.php','EmergencyExport.php','worker.php']
 old_fixed={n:sha((old/'control'/n).read_bytes()) for n in fixed_names};new_fixed={n:sha((dest/'control'/n).read_bytes()) for n in fixed_names}
 check('legacy fixed control matches accepted private 28-table release',om.get('source_commit')=='7d608965bfd989da05a6a284efe3f92dd8d0d747' and old_fixed=={'Slots.php': 'bcfe644cb3525b48cda5456ab3402727917142bb349da0327810c7df4753e5e1', 'MigrationJournal.php': '163d4e5fb3de6270773fc92cd401d34c00f0a5fd79fe8674ffe5b45800340b84', 'Dispatch.php': '21c797ec4fdc97d454f430082744fa50059d336be316cb1278ac824f5f771047', 'FixedGate.php': '867d2053a40730185bea9f7a332b5223b3f52b20754d62def698473eb5f5c40c', 'EmergencyExport.php': '6769a4bb9e731b359e94a5ebfde7bd77bfac2f8473c1198c803240a9ae024d76', 'worker.php': '6e6e3f602669bf047b6584f1ff55e8d48d29902b10de8a4dc6c4a16eb719b5c4'})
 check('old fixed control differs from allocation-aware fixed control',old_fixed['MigrationJournal.php']!=new_fixed['MigrationJournal.php'] and old_fixed['Slots.php']!=new_fixed['Slots.php'])
 check('28-table source schema exact match across generations',(old/'core/schema.sql').read_bytes()==(dest/'core/schema.sql').read_bytes())
 trust=run('-r','echo base64_encode(sodium_crypto_sign_publickey_from_secretkey(file_get_contents($argv[1])));',signer)
 import secrets
 recovery=secrets.token_hex(32);token=secrets.token_hex(32);tf=w/'install-token';tf.write_text(token);tf.chmod(0o600)
 for root in (old,ref,dest,target,restore):
  for n,b in [('release-trust.pub',trust),('install-token.json',json.dumps({'sha256':sha(token.encode())})),('update-recovery.json',json.dumps({'sha256':sha(recovery.encode())}))]:
   (root/n).write_text(b);(root/n).chmod(0o600)
 check('actual prior fixed installation creates 28 tables',call('install',old,'sokna_upgrade_old',tf)['tables']==28)
 historic=call('ga',old);check('historical GA ticket and payment created',historic['material']['finance']['sales_irr']=='250000')
 check('actual reference installation creates 28 tables',call('install',ref,'sokna_upgrade_reference',tf)['tables']==28)
 plan=w/'migration.json';prepared=call('plan',ref,target/'core/schema.sql',plan);check('three engine-specific additive fingerprints generated',prepared['tables']==31 and len(json.loads(plan.read_text())['steps'])==3)
 # The old fixed loader checks the exact historical manifest keys before validating
 # the migration plan. Test both signed forms; legacy mode is an explicit factory
 # contract for old targets, not a bypass of signature or migration validation.
 versioned=w/'versioned.zip';run(factory,target/'core','baseline','qa-allocation-six','1',signer,versioned,plan,env=os.environ|{'SOKNA_COMPONENT_ROOT':str(target),'SOKNA_LEGACY_UPDATE_MANIFEST':'0'})
 signed=w/'signed.zip';run(factory,target/'core','baseline','qa-allocation-six','1',signer,signed,plan,env=os.environ|{'SOKNA_COMPONENT_ROOT':str(target),'SOKNA_LEGACY_UPDATE_MANIFEST':'1'})
 with zipfile.ZipFile(signed) as z,zipfile.ZipFile(versioned) as v:
  manifest=json.loads(z.read('manifest.json'));modern=json.loads(v.read('manifest.json'));assert manifest['mode']=='migration' and manifest['plan']==plan.read_text()
  check('legacy wire manifest omits only version metadata; all signed file and migration contracts identical',set(modern)-set(manifest)=={'product_version','build_id'} and all(modern[k]==value for k,value in manifest.items()) and all(z.read(n)==v.read(n) for n in z.namelist() if n not in ('manifest.json','manifest.sig')) and set(z.namelist())==set(v.namelist()))
  check('versioned signed update binds exact target identity',modern['product_version']==tm['product_version'] and modern['build_id']==tm['build_id'])
 # Verify the exact signed archive is rejected at stage by the old real fixed loader,
 # not merely by an isolated DDL mock. Preserve source config, files, release state and data.
 state=(old/'release-state.json').read_bytes();cfg=(old/'config.json').read_bytes()
 denied_modern=call('control',old,recovery,'stage',versioned);print('OLD_VERSIONED_RESPONSE',json.dumps(denied_modern),flush=True);check('old fixed rejects unsupported versioned manifest before staging',denied_modern=={'ok':False,'error':'document fields'})
 denied=call('control',old,recovery,'stage',signed);print('OLD_LEGACY_RESPONSE',json.dumps(denied),flush=True);check('old fixed authenticated Dispatch rejects new valid plan before staging',denied=={'ok':False,'error':'migration contract'})
 check('old release state and config unchanged after rejection',(old/'release-state.json').read_bytes()==state and (old/'config.json').read_bytes()==cfg and not list((old/'releases').iterdir()))
 check('old actual database and historic ticket unchanged after rejection',call('read',old,historic['event'],historic['reservation'])=={'tables':28,'material':historic['material']})
 check('old fixed files unchanged',all(sha((old/'control'/n).read_bytes())==h for n,h in old_fixed.items()))
 # Supported alternative: freeze source, export portable backup using independent rescue,
 # restore 28-table state into a fresh new fixed root, then use normal signed upgrade.
 check('old fixed worker captures real automatic backup',run(old/'control/worker.php')=='completed')
 backup=w/'old.skb';ex=call('rescue',old,recovery,password,'automatic',backup);check('old independent rescue produces authenticated portable backup',backup.read_bytes().startswith(b'SOKNA-SKB1\n') and ex['sha256']==sha(backup.read_bytes()))
 check('restore to empty new fixed 28-table destination',call('restore',dest,'sokna_upgrade_destination',tf,backup,password)['installed'])
 check('restored GA payment, original ticket and keyring match',call('read',dest,historic['event'],historic['reservation'])=={'tables':28,'material':historic['material']})
 def control(action,archive=None):
  r=call('control',dest,recovery,action,*([archive] if archive else []));assert r['ok'],r;return r['status']
 modern_stage=call('control',ref,recovery,'stage',versioned);check('new fixed accepts modern signed manifest on separate reference root',modern_stage['ok'] and modern_stage['status']['phase']=='staged')
 check('same signed archive accepted by new fixed staging',control('stage',signed)['phase']=='staged')
 s=control('prepare');check('prepare pins real recovery point at checkpoint zero',s['phase']=='migration_pending' and s['migration_next']==0 and s['recovery_recorded'])
 blocked=call('control',dest,recovery,'probe');check('premature publication denied',not blocked['ok'])
 for n in range(1,4):
  s=control('migrate');check('DDL checkpoint '+str(n),s['migration_next']==n and s['migration_phase']==('schema_complete' if n==3 else 'checkpoint'))
 check('rollback denied during pending migration',not call('control',dest,recovery,'rollback')['ok'])
 s=control('probe');check('published candidate verified by fixed control; journal closed',s['phase']=='ready' and s['current']=='qa-allocation-six' and s['current_files_verified'] and s['migration_phase'] is None and s['previous'] is None)
 check('actual config and schema publish 31-table catalog',call('read',dest,historic['event'],historic['reservation'])=={'tables':31,'material':historic['material']})
 check('unsigned schema rollback remains denied',not call('control',dest,recovery,'rollback')['ok'])
 check('new fixed files unchanged during signed upgrade',all(sha((dest/'control'/n).read_bytes())==h for n,h in new_fixed.items()))
 # Ordinary default gate is asserted before testing synthetic seat operations.
 seat=call('seat',dest);check('upgraded core creates mixed seat booking under explicit QA composition',seat['gate_closed'] and len(seat['material']['seats'])==2 and seat['material']['finance']['sales_irr']=='250000')
 check('fixed worker captures new 31-table automatic backup',run(dest/'control/worker.php')=='completed')
 # Deliberately break only this disposable active slot and point its config at an absent DB.
 release=dest/'releases/qa-allocation-six';(release/'core/PortableWeb.php').write_text('<?php // disposable damage');(release/'engine/Control.php').write_text('<?php // disposable damage');cfg=json.loads((dest/'config.json').read_text());cfg['db']['db_name']='sokna_upgrade_missing';(dest/'config.json').write_text(json.dumps(cfg));(dest/'config.json').chmod(0o600)
 check('fixed status detects damaged active slot',not control('status')['current_files_verified'])
 emerg=w/'new.skb';ex=call('rescue',dest,recovery,password,'automatic',emerg);check('new independent rescue exports 31-table snapshot without source DB or engine',emerg.read_bytes().startswith(b'SOKNA-SKB1\n') and ex['sha256']==sha(emerg.read_bytes()))
 pin=w/'pin.skb';px=call('rescue',dest,recovery,password,'pinned',pin);check('old pre-migration pin remains independently exportable',px['schema']==sha((old/'core/schema.sql').read_bytes()))
 check('31-table emergency restore to empty installation',call('restore',restore,'sokna_upgrade_restore',tf,emerg,password)['installed'])
 check('restored original GA ticket and payment unchanged',call('read',restore,historic['event'],historic['reservation'])=={'tables':31,'material':historic['material']})
 check('restored assigned-seat ticket and exact finances unchanged',call('read',restore,seat['event'],seat['reservation'])=={'tables':31,'material':seat['material']})
 receipt={'source_commit':os.environ.get('GITHUB_SHA'),'old_source_commit':om.get('source_commit'),'new28_source_commit':rm.get('source_commit'),'new31_source_commit':tm.get('source_commit'),'old_archive_sha256':sha(old_zip.read_bytes()),'old_fixed':old_fixed,'new_fixed':new_fixed,'new28_archive_sha256':sha(new28_zip.read_bytes()),'new31_archive_sha256':sha(new31_zip.read_bytes()),'signed_migration_sha256':sha(signed.read_bytes()),'plan_sha256':prepared['plan_sha256'],'direct_legacy_upgrade':'REJECTED_BY_FIXED_ALLOWLIST','fresh_destination_restore_then_signed_upgrade':'PASS','checks':checks,'production_authorized':False,'synthetic_only':True}
 output.write_text(json.dumps(receipt,indent=2));print('FIXED_UPGRADE_ALTERNATIVE_PASS',flush=True)
