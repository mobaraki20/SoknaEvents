#!/usr/bin/env python3
"""Exact control-v2 qualification extension of the existing factory; synthetic only."""
import argparse,json,zipfile
from pathlib import Path
from receipt import inspect_clean,load,require,digest,COMMIT,HEX
from seat_release_receipt import PRIVATE_DIFFERENCES
ENGINES=('mysql-8.0','mariadb-10.6','php-8.4')
CHECKS={'live writer lock blocks control staging','interrupted slot publication can resume only exact signed bytes','real candidate process interruption leaves prepared state and old active pointer','same signed release replay rejected','runtime detects active control byte corruption','immutable control rollback succeeds without loading broken slot','rollback does not reset high-water','new policy really accepts previously rejected signed migration','signed actual DDL step 3','old control cannot rollback across changed application schema','historical ticket and finance preserved through real structural change','independent restore old schema','independent restore new schema','new snapshot preserves old and allocated reservations','fresh restore has new control identity and rejects old signed release','trust anchor and original fixed files never replaced','actual synthetic future catalog captured with matching core contract','immutable rescue transports authenticated future catalog','portable rescue retains future row; ordinary inspect rejects mismatched schema and accepts matching contract'}
HTTP={'stable control status from normal HTTP entrypoint','signed control upload through ordinary HTTP','control HTTP prepare records verified recovery point','control HTTP probe publishes new active slot','selected control retains exact allocated ticket and amount','HTTP control status independent of corrupted selected slot','independent HTTP control recovery export','HTTP control rollback works without loading corrupted slot','HTTP replay rejected after rollback','exact wrapper restores original allocated ticket and amount','same original installer byte digest unchanged'}
def validate_control_checks(r):
 checks=r.get('checks')
 require(isinstance(checks,list) and all(isinstance(x,str) for x in checks) and type(r.get('passed')) is int and r['passed']>=56 and len(checks)==len(set(checks))==r['passed'] and CHECKS<=set(checks),'control checks')

def check_contract_selftest():
 # The former marker alone does not establish the stronger current contract.
 full=sorted(CHECKS);full.extend('synthetic unrelated check '+str(i) for i in range(56-len(full)))
 validate_control_checks({'checks':full,'passed':len(full)})
 marker="portable rescue retains future row; ordinary inspect rejects mismatched schema and accepts matching contract"
 for altered in ([x if x!=marker else "portable rescue retains actual future row without authorizing old core restore" for x in full],[x if x!=marker else 'synthetic replacement' for x in full],full[:-1]+[full[0]]):
  try:validate_control_checks({'checks':altered,'passed':len(altered)})
  except ValueError:continue
  raise RuntimeError('weakened control receipt accepted')

def emit(old,new,receipt,engine,commit,run,attempt,template,universal=None):
 require(COMMIT.fullmatch(commit) and run.isdigit() and attempt.isdigit() and engine in ENGINES,'identity')
 a,b=inspect_clean(old,commit),inspect_clean(new,commit)
 for p,profile in ((old,'delivery-v3'),(new,'allocation-v5')):
  with zipfile.ZipFile(p) as z:
   m=load(z.read('MANIFEST.json'));require(m.get('schema_profile')==profile and m.get('control_profile')=='versioned-v2' and 'private/control/ControlAnchor.php' in m['files'],'control profile')
 payload={n:v for n,v in m['files'].items() if n not in PRIVATE_DIFFERENCES}
 r=load(receipt.read_text());require(r.get('source_commit')==commit and r.get('run_id')==run and r.get('run_attempt')==attempt and r.get('zip28_sha256')==a['sha256'] and r.get('zip31_sha256')==b['sha256'] and r.get('production_authorized') is False and r.get('synthetic_only') is True,'control receipt identity')
 validate_control_checks(r)
 version='8.4.' if engine=='php-8.4' else '8.3.';require(r['php_version'].startswith(version),'native PHP')
 if engine=='php-8.4':
  require(universal is not None,'HTTP receipt');u=load(universal.read_text());require(u.get('base_zip_sha256')==b['sha256'] and u.get('php_version','').startswith(version) and u.get('passed',0)>=73 and HTTP<=set(u.get('checks',[])) and u.get('production_authorized') is False,'exact native HTTP')
 return {'format':1,'engine':engine,'source_commit':commit,'run_id':run,'run_attempt':attempt,'zip28_sha256':a['sha256'],'zip_sha256':b['sha256'],'schema_sha256':b['schema_sha256'],'payload':payload,'wrapper_template_sha256':digest(template),'php_version':r['php_version'],'core_checks':r['passed'],'core_receipt_sha256':digest(receipt),'universal_receipt_sha256':digest(universal) if universal else None,'check':'PASS','production_authorized':False}
def aggregate(rs,commit,run,attempt):
 require(COMMIT.fullmatch(commit) and run.isdigit() and attempt.isdigit(),'identity');by={}
 for r in rs:
  e=r.get('engine');require(e in ENGINES and e not in by and r.get('format')==1 and r.get('source_commit')==commit and r.get('run_id')==run and r.get('run_attempt')==attempt and r.get('check')=='PASS' and r.get('production_authorized') is False and r.get('core_checks',0)>=56,'receipt identity')
  require(all(isinstance(r.get(k),str) and HEX.fullmatch(r[k]) for k in ('zip28_sha256','zip_sha256','schema_sha256','wrapper_template_sha256','core_receipt_sha256')),'package hashes');require(isinstance(r.get('payload'),dict) and len(r['payload'])>=90 and not (set(r['payload'])&PRIVATE_DIFFERENCES),'payload')
  require(r.get('php_version','').startswith('8.4.' if e=='php-8.4' else '8.3.'),'native PHP')
  if e=='php-8.4':require(isinstance(r.get('universal_receipt_sha256'),str) and HEX.fullmatch(r['universal_receipt_sha256']),'HTTP receipt')
  by[e]=r
 require(set(by)==set(ENGINES),'missing engine');first=by[ENGINES[0]];require(all(all(r[k]==first[k] for k in ('zip28_sha256','zip_sha256','schema_sha256','payload','wrapper_template_sha256')) for r in by.values()),'cross-engine exact ZIP mismatch')
 return {'format':1,'classification':'CONTROL_V2_EXACT_QA_ACCEPTED_NOT_PRODUCTION','control_profile':'versioned-v2','source_commit':commit,'run_id':run,'run_attempt':attempt,'zip28_sha256':first['zip28_sha256'],'zip_sha256':first['zip_sha256'],'schema_sha256':first['schema_sha256'],'payload':first['payload'],'wrapper_template_sha256':first['wrapper_template_sha256'],'checks':dict.fromkeys(ENGINES,'PASS'),'php_versions':{e:r['php_version'] for e,r in by.items()},'production_authorized':False}
def main():
 check_contract_selftest()
 p=argparse.ArgumentParser(description=__doc__);sub=p.add_subparsers(dest='command',required=True);e=sub.add_parser('emit')
 for n in ('old','new','receipt'):e.add_argument(n,type=Path)
 e.add_argument('engine',choices=ENGINES);e.add_argument('commit');e.add_argument('run');e.add_argument('attempt');e.add_argument('template',type=Path);e.add_argument('--universal',type=Path)
 a=sub.add_parser('aggregate');a.add_argument('commit');a.add_argument('run');a.add_argument('attempt');a.add_argument('receipts',nargs='+',type=Path);v=p.parse_args();r=emit(v.old,v.new,v.receipt,v.engine,v.commit,v.run,v.attempt,v.template,v.universal) if v.command=='emit' else aggregate([load(x.read_text()) for x in v.receipts],v.commit,v.run,v.attempt);print(json.dumps(r,sort_keys=True))
if __name__=='__main__':main()
