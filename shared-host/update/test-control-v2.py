#!/usr/bin/env python3
"""Actual database control-generation upgrade, restrictive→expanded signed policy,
crash boundaries and independent rescue. Only disposable packages and DBs."""
import hashlib,json,os,secrets,shutil,subprocess,sys,tempfile,time,zipfile
from pathlib import Path
if os.environ.get('GITHUB_ACTIONS')!='true' or os.environ.get('SOKNA_DISPOSABLE_DB')!='YES':raise RuntimeError('disposable only')
source28,source31,signer,output=map(Path,sys.argv[1:]);base=Path(__file__).resolve().parents[2];driver=base/'shared-host/update/test-control-v2-fixture.php';builder=base/'shared-host/update/build-control.php';codebuilder=base/'shared-host/update/build-code.php';checks=[]
sha=lambda b:hashlib.sha256(b).hexdigest()
def check(name,ok):
 if not ok:raise AssertionError(name)
 checks.append(name);print('PASS '+name,flush=True)
def php(*a,env=None):return subprocess.check_output(['php',*map(str,a)],env=env,text=True).strip()
def call(op,root,*a):
 r=subprocess.run(['php',str(driver),op,str(root),*map(str,a)],text=True,capture_output=True)
 if r.returncode or not r.stdout:raise RuntimeError(f'{op}: {r.returncode}: {r.stderr[-2000:]}')
 return json.loads(r.stdout)
def unpack(z,path):
 with zipfile.ZipFile(z) as f:
  m=json.loads(f.read('MANIFEST.json'));assert m.get('control_profile')=='versioned-v2'
  for n,s in m['files'].items():
   b=f.read(n);assert len(b)==s['bytes'] and sha(b)==s['sha256'] and n.startswith(('private/','web/')) and '..' not in Path(n).parts
   p=path/n;p.parent.mkdir(parents=True,exist_ok=True);p.write_bytes(b);p.chmod(0o600)
  for n in m['directories']:(path/n).mkdir(parents=True,exist_ok=True)
 root=path/'private';root.chmod(0o700)
 for p in root.rglob('*'):
  if p.is_dir():p.chmod(0o700)
 return root,m
names=['Dispatch.php','FixedGate.php','MigrationJournal.php','Slots.php'];password='Synthetic independent control recovery 1405!'
with tempfile.TemporaryDirectory(prefix='sokna-control-v2-') as td:
 w=Path(td);root,m28=unpack(source28,w/'installed');ref,_=unpack(source28,w/'ref');target,m31=unpack(source31,w/'target');restore28,_=unpack(source28,w/'restore28');restore31,_=unpack(source31,w/'restore31')
 trust=php('-r','echo base64_encode(sodium_crypto_sign_publickey_from_secretkey(file_get_contents($argv[1])));',signer);assert (root/'release-trust.pub').read_text()==trust
 # Fixture tokens match exact factory artifacts; no changes to any package file.
 tokenfile=Path(os.environ['CONTROL_TOKEN28']);recovery=Path(os.environ['CONTROL_RECOVERY28']).read_text();token31=Path(os.environ['CONTROL_TOKEN31'])
 immutable={n:sha((root/n).read_bytes()) for n in ['control/ControlAnchor.php','control/worker.php','control/EmergencyExport.php','control-baseline.json','release-trust.pub','rescue-manifest.json',*['control/'+n for n in names]]}
 check('actual V2 clean installation has 28 tables',call('install',root,'sokna_upgrade_old',tokenfile)['tables']==28)
 check('reference installation has 28 tables',call('install',ref,'sokna_upgrade_reference',tokenfile)['tables']==28)
 historic=call('ga',root);check('historical ticket and money recorded',historic['material']['finance']['sales_irr']=='250000')
 schema=sha((root/'core/schema.sql').read_bytes());initial=call('v2',root,recovery,'control-status')['status'];baseline=initial['control_active'];installation=initial['control_installation']
 def act(a,p=None,key=recovery):return call('v2',root,key,a,*([p] if p is not None else []))
 def ok(a,p=None):
  v=act(a,p);assert v['ok'],(a,v);return v['status']
 def reject(a,p=None,key=recovery):return act(a,p,key)['ok'] is False
 def mk(name,prev,seq,mode='normal',schema_arg=schema,release='baseline',installation_arg=installation):
  d=w/(name+'-files');d.mkdir()
  for n in names:shutil.copyfile(target/'control'/n,d/n)
  if mode=='restrict':
   p=d/'MigrationJournal.php';s=p.read_text();anchor='$allocation=$m[\'format\']===self::ALLOCATION_FORMAT;';assert anchor in s;p.write_text(s.replace(anchor,anchor+"if($allocation)throw new RuntimeException('synthetic prior policy');"))
  if mode=='broken':(d/'Dispatch.php').write_text('<?php declare(strict_types=1); throw new RuntimeException("synthetic candidate probe failure");')
  if mode=='crash':(d/'Dispatch.php').write_text('<?php declare(strict_types=1); exit(97);')
  out=w/(name+'.zip');rec=json.loads(php(builder,d,prev,seq,installation_arg,schema_arg,release,signer,out));return out,rec['control_digest']
 def damaged(p,out,mode):
  with zipfile.ZipFile(p) as src,zipfile.ZipFile(out,'w',compression=zipfile.ZIP_STORED) as dst:
   for info in src.infolist():
    b=src.read(info);b=(bytes([b[0]^1])+b[1:]) if (mode=='sig' and info.filename=='manifest.sig') or (mode=='payload' and info.filename=='Slots.php') else b;dst.writestr(info,b)
   if mode=='path':dst.writestr('../outside.php',b'unsafe')
  return out
 p1,id1=mk('restricted',baseline,1,'restrict');st0=(root/'control-state.json').read_bytes()
 check('wrong independent credential rejects control action',reject('control-stage',p1,key='0'*64))
 check('invalid detached signature rejected',reject('control-stage',damaged(p1,w/'sig.zip','sig')))
 check('payload hash mismatch rejected',reject('control-stage',damaged(p1,w/'payload.zip','payload')))
 check('archive traversal and extra member rejected',reject('control-stage',damaged(p1,w/'path.zip','path')) and not (w/'outside.php').exists())
 wrong,_=mk('wrong-predecessor','0'*64,1);check('valid signature with wrong predecessor rejected',reject('control-stage',wrong))
 wrong,_=mk('wrong-schema',baseline,1,schema_arg='0'*64);check('signed package for another schema rejected',reject('control-stage',wrong))
 wrong,_=mk('wrong-installation',baseline,1,installation_arg='0'*64);check('signed package from another installation rejected',reject('control-stage',wrong))
 check('invalid inputs never change state', (root/'control-state.json').read_bytes()==st0)
 ready=w/'locked';done=w/'release-lock';proc=subprocess.Popen(['php',str(driver),'lock',str(root),str(ready),str(done)],stdout=subprocess.PIPE,stderr=subprocess.PIPE)
 try:
  for _ in range(300):
   if ready.exists():break
   time.sleep(.02)
  check('live writer lock blocks control staging',ready.exists() and reject('control-stage',p1))
 finally:done.touch();proc.communicate(timeout=10)
 # Simulate interruption after atomic slot rename but before state write, using exact signed bytes.
 orphan=root/'control-releases'/id1;orphan.mkdir(mode=0o700)
 with zipfile.ZipFile(p1) as z:
  for n in z.namelist():q=orphan/n;q.write_bytes(z.read(n));q.chmod(0o600)
 check('interrupted slot publication can resume only exact signed bytes',ok('control-stage',p1)['control_phase']=='staged')
 check('runtime stops while control staged',not call('runtime',root)['ok'])
 check('ordinary application update blocked while control pending',reject('stage',p1))
 check('probe cannot run before verified recovery point',reject('control-probe'))
 st=ok('control-prepare');check('real encrypted control recovery pinned',st['control_phase']=='prepared' and st['control_recovery_recorded'])
 check('runtime stays stopped across fresh process',not call('runtime',root)['ok'])
 check('signed restrictive policy atomically published',ok('control-probe')['control_active']==id1 and call('runtime',root)['control']==id1)
 check('historical money and ticket unchanged',call('read',root,historic['event'],historic['reservation'])=={'tables':28,'material':historic['material']})
 check('same signed release replay rejected',reject('control-stage',p1))
 plan=w/'migration.json';check('engine-specific actual schema fingerprints',call('plan',ref,target/'core/schema.sql',plan)['tables']==31)
 signed=w/'app-migration.zip';php(codebuilder,target/'core','baseline','qa-control-allocation','1',signer,signed,plan,env=os.environ|{'SOKNA_COMPONENT_ROOT':str(target)})
 check('selected signed restrictive migration policy rejects real allocation plan',reject('stage',signed))
 bad,id2=mk('broken',id1,2,'broken');ok('control-stage',bad);ok('control-prepare');check('signed but faulty control cannot publish',reject('control-probe') and ok('control-status')['control_active']==id1 and not call('runtime',root)['ok'])
 pin=w/'pin.skb';check('independent encrypted control rescue works while faulty candidate staged',call('v2-rescue',root,recovery,password,'control',pin)['ok'] and pin.read_bytes().startswith(b'SOKNA-SKB1\n'))
 check('prepublication abort resumes old control without reducing high-water',ok('control-abort')['control_high_water']==2 and call('runtime',root)['control']==id1)
 check('aborted signed sequence cannot replay',reject('control-stage',bad))
 crash,id3=mk('crash',id1,3,'crash');ok('control-stage',crash);ok('control-prepare');r=subprocess.run(['php',str(driver),'v2',str(root),recovery,'control-probe'],capture_output=True);check('real candidate process interruption leaves prepared state and old active pointer',r.returncode==97 and ok('control-status')['control_phase']=='prepared' and ok('control-status')['control_active']==id1 and not call('runtime',root)['ok']);ok('control-abort')
 good,id4=mk('expanded',id1,4);ok('control-stage',good);ok('control-prepare');check('expanded signed control published',ok('control-probe')['control_active']==id4)
 # An active slot with corrupted bytes must fail closed, but immutable rollback remains available.
 corrupt=root/'control-releases'/id4/'Slots.php';corrupt.write_bytes(corrupt.read_bytes()+b'\n// corruption');check('runtime detects active control byte corruption',not call('runtime',root)['ok'] and not ok('control-status')['control_files_verified']);check('immutable control rollback succeeds without loading broken slot',ok('control-rollback')['control_active']==id1 and call('runtime',root)['ok']);check('rollback does not reset high-water',ok('control-status')['control_high_water']==4 and reject('control-stage',good))
 good,id5=mk('expanded-final',id1,5);ok('control-stage',good);ok('control-prepare');ok('control-probe');check('new policy really accepts previously rejected signed migration',ok('stage',signed)['phase']=='staged')
 check('control change while app staged rejected',reject('control-stage',good));check('actual app migration pins recovery and stops runtime',ok('prepare')['migration_phase']=='checkpoint' and not call('runtime',root)['ok'])
 check('control rollback forbidden while schema journal active',reject('control-rollback'))
 for i in range(3):check('signed actual DDL step '+str(i+1),ok('migrate')['migration_next']==i+1)
 check('schema complete remains blocked before publish',not call('runtime',root)['ok']);check('signed app publishes 31-table schema through selected control',ok('probe')['current']=='qa-control-allocation' and call('runtime',root)['control']==id5)
 check('old control cannot rollback across changed application schema',reject('control-rollback'))
 check('historical ticket and finance preserved through real structural change',call('read',root,historic['event'],historic['reservation'])=={'tables':31,'material':historic['material']})
 seat=call('seat',root);check('new allocated seat sale and money works after migration',seat['material']['finance']['sales_irr']=='250000' and len(seat['material']['seats'])==2)
 check('stable cron dispatch selects active control',php(root/'control/worker.php') in ('completed','not_due'))
 oldbackup=w/'old.skb';check('pre-migration pinned backup remains independently exportable',call('v2-rescue',root,recovery,password,'pinned',oldbackup)['schema']==schema)
 newbackup=w/'new.skb';# break the selected control, not immutable rescue
 (root/'control-releases'/id5/'Dispatch.php').write_text('<?php invalid broken');check('new automatic backup exports without selected control',call('v2-rescue',root,recovery,password,'automatic',newbackup)['schema']==sha((target/'core/schema.sql').read_bytes()))
 check('independent restore old schema',call('restore',restore28,'sokna_upgrade_restore28',tokenfile,oldbackup,password)['installed'])
 check('fresh restore has new control identity and rejects old signed release',call('v2',restore28,recovery,'control-status')['status']['control_installation']!=installation and not call('v2',restore28,recovery,'control-stage',p1)['ok'])
 check('old snapshot preserves historical payment and ticket',call('read',restore28,historic['event'],historic['reservation'])=={'tables':28,'material':historic['material']})
 check('independent restore new schema',call('restore',restore31,'sokna_upgrade_restore31',token31,newbackup,password)['installed'])
 check('new snapshot preserves old and allocated reservations',call('read',restore31,historic['event'],historic['reservation'])=={'tables':31,'material':historic['material']} and call('read',restore31,seat['event'],seat['reservation'])=={'tables':31,'material':seat['material']})
 # Independent rescue transport ABI test with a real synthetic future table; no new
 # feature or unsigned migration is shipped. Future restore code needs its own review.
 future=w/'future-core';shutil.copytree(target/'core',future)
 f=future/'schema.sql';f.write_bytes(f.read_bytes()+b'\nCREATE TABLE qa_control_extension (id INT NOT NULL PRIMARY KEY, label VARCHAR(40) NOT NULL) ENGINE=InnoDB;\n')
 f=future/'BusinessSnapshot.php';v=f.read_text();a="  if($allocation)return [self::ALLOCATION_FORMAT,";assert a in v
 v=v.replace(a,"  if($allocation&&str_contains($schema,'CREATE TABLE qa_control_extension ('))return ['sokna-events-business-portable-v1',[...self::TABLES,'payment_intents','payment_observations','ticket_sms_attempts','venue_layouts','event_seating','seat_allocations','qa_control_extension']];\n"+a,1)
 a=' private static function validateBusiness(PDO $p,string $format):void{';assert a in v;v=v.replace(a,a+"\n  if($format==='sokna-events-business-portable-v1')$format=self::ALLOCATION_FORMAT;",1);f.write_text(v)
 check('actual synthetic future catalog captured with matching core contract',call('future-capture',restore31,future)['tables']==32)
 portable=w/'portable.skb';check('immutable rescue transports authenticated future catalog',call('v2-rescue',restore31,recovery,password,'control',portable)['schema']==sha((future/'schema.sql').read_bytes()))
 inspect=w/'future-inspect';inspect.mkdir(mode=0o700);v=call('future-inspect',restore31,future/'schema.sql',inspect,portable,password);check('portable rescue retains actual future row without authorizing old core restore',v=={'tables':32,'rows':['MQ==','U3ludGhldGljIGZ1dHVyZSB0YWJsZQ=='],'ordinary_restore_rejected':True})
 check('trust anchor and original fixed files never replaced',all(sha((root/n).read_bytes())==v for n,v in immutable.items()))
 output.write_text(json.dumps({'source_commit':os.environ.get('GITHUB_SHA'),'run_id':os.environ.get('GITHUB_RUN_ID'),'run_attempt':os.environ.get('GITHUB_RUN_ATTEMPT'),'php_version':php('-r','echo PHP_VERSION;'),'zip28_sha256':sha(source28.read_bytes()),'zip31_sha256':sha(source31.read_bytes()),'checks':checks,'passed':len(checks),'production_authorized':False,'synthetic_only':True},indent=2));print('CONTROL_V2_PASS',len(checks),flush=True)
