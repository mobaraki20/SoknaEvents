#!/usr/bin/env python3
"""Exact assigned-seat package decision. Extends the existing release factory.
Only disposable keys/data may enter these receipts. No production authorization.
"""
import argparse,hashlib,json,os,re,zipfile
from pathlib import Path
from receipt import inspect_clean,load,require,digest,COMMIT,HEX
ENGINES=('mysql-8.0','mariadb-10.6','php-8.4')
PRIVATE_DIFFERENCES={'private/release-trust.pub','private/install-token.json','private/update-recovery.json'}
BROWSER_CHECKS={'official installed schema enables seating through unchanged staff dispatcher','verified buyer has two allocated seats','actual browser seat change reissues and invalidates prior QR','replacement QR resolves new seat and same group size','full 1200-seat group reserved by official staff endpoint','full large group has 1200 exact historical labels','large group paginated image output','complete group text contains every seat and same QR','paid owner downloads real JPEG','staff downloads real PNG with seat label','other verified phone cannot open ticket link','browser status refresh reconciles synthetic delivery'}|{'large map local pan and bounded document '+str(x) for x in (1440,390,320,430)}
UNIVERSAL_CHECKS={'exact wrapper official seating enabled by installed schema','exact wrapper ordinary staff sale and ticket through Apache HTTP','exact wrapper restores original allocated ticket and amount','same original installer byte digest unchanged'}

def emit(archive,visual,corelog,engine,commit,run,attempt,template,universal=None):
 require(engine in ENGINES and COMMIT.fullmatch(commit) and run.isdigit() and attempt.isdigit(),'factory identity')
 clean=inspect_clean(archive,commit)
 with zipfile.ZipFile(archive) as z:
  m=load(z.read('MANIFEST.json'));schema=z.read('private/core/schema.sql').decode()
  require(m.get('schema_profile')=='allocation-v5' and len(re.findall(r'^CREATE TABLE [a-z_]+ \(',schema,re.M))==31,'31-table allocation profile')
  payload={n:v for n,v in m['files'].items() if n not in PRIVATE_DIFFERENCES}
 r=load((visual/'buyer-receipt.json').read_text())
 require(r.get('source_commit')==commit and r.get('run_id')==run and r.get('run_attempt')==attempt and r.get('zip_sha256')==clean['sha256'] and r.get('seat_profile') is True and r.get('synthetic_data') is True and r.get('production_authorized') is False and r.get('provider_calls')=='in-process synthetic only' and r.get('jpeg')=='PASS','browser exact package identity')
 require(BROWSER_CHECKS<=set(r.get('checks',[])),'missing browser checks')
 require((r.get('php_version','').startswith('8.4.') if engine=='php-8.4' else r.get('php_version','').startswith('8.3.')),'native PHP version')
 require(all(re.fullmatch(r'[A-Za-z0-9_.-]+',n) and HEX.fullmatch(v) and digest(visual/n)==v for n,v in r.get('outputs',{}).items()),'visual evidence hashes')
 require({'buyer-ticket.jpg','staff-ticket.png','large-map-390.png','large-map-1440.png','staff-seat-change-390.png','staff-reissued-ticket-390.png'}<=set(r['outputs']),'required visual outputs')
 text=corelog.read_text();require('PASS concurrent public and staff channels have exactly one winner' in text and 'PASS one competing allocation persists in shared database' in text and sum(l.startswith('PASS ') for l in text.splitlines())>=62,'actual native core and concurrency checks')
 if engine=='php-8.4':
  require(universal is not None,'universal receipt missing');u=load(universal.read_text());require(u.get('base_zip_sha256')==clean['sha256'] and u.get('php_version','').startswith('8.4.') and u.get('passed',0)>=64 and UNIVERSAL_CHECKS<=set(u.get('checks',[])) and u.get('production_authorized') is False,'native PHP 8.2 exact wrapper')
 return {'format':1,'engine':engine,'source_commit':commit,'run_id':run,'run_attempt':attempt,'zip_sha256':clean['sha256'],'schema_sha256':clean['schema_sha256'],'payload':payload,'wrapper_template_sha256':digest(template),'php_version':r['php_version'],'core_checks':sum(l.startswith('PASS ') for l in text.splitlines()),'browser_checks':len(r['checks']),'browser_receipt_sha256':digest(visual/'buyer-receipt.json'),'universal_receipt_sha256':digest(universal) if universal else None,'check':'PASS','production_authorized':False}

def aggregate(receipts,commit,run,attempt):
 require(COMMIT.fullmatch(commit) and run.isdigit() and attempt.isdigit(),'factory identity')
 engines={}
 for r in receipts:
  e=r.get('engine');require(e in ENGINES and e not in engines,'engine receipt');require(r.get('format')==1 and r.get('source_commit')==commit and r.get('run_id')==run and r.get('run_attempt')==attempt and r.get('production_authorized') is False and r.get('check')=='PASS','receipt identity or failed check')
  require(r.get('core_checks',0)>=62 and r.get('browser_checks',0)>=len(BROWSER_CHECKS),'missing checks')
  require(all(isinstance(r.get(k),str) and HEX.fullmatch(r[k]) for k in ('zip_sha256','schema_sha256','wrapper_template_sha256','browser_receipt_sha256')),'package hashes')
  require(isinstance(r.get('payload'),dict) and len(r['payload'])>=80 and not (set(r['payload'])&PRIVATE_DIFFERENCES),'payload set')
  if e=='php-8.4':require(r.get('php_version','').startswith('8.4.') and isinstance(r.get('universal_receipt_sha256'),str) and HEX.fullmatch(r['universal_receipt_sha256']),'native wrapper evidence')
  else:require(r.get('php_version','').startswith('8.3.'),'native PHP8.3 engine')
  engines[e]=r
 require(set(engines)==set(ENGINES),'missing engine or PHP8.4 evidence')
 first=engines['mysql-8.0'];require(all(all(r[k]==first[k] for k in ('zip_sha256','schema_sha256','payload','wrapper_template_sha256')) for r in engines.values()),'cross-engine exact allocation ZIP mismatch')
 return {'format':1,'classification':'ALLOCATION_V5_EXACT_QA_ACCEPTED_NOT_PRODUCTION','source_commit':commit,'run_id':run,'run_attempt':attempt,'zip_sha256':first['zip_sha256'],'schema_sha256':first['schema_sha256'],'wrapper_template_sha256':first['wrapper_template_sha256'],'payload':first['payload'],'checks':dict.fromkeys(ENGINES,'PASS'),'php_versions':{e:r['php_version'] for e,r in engines.items()},'production_authorized':False}

def main():
 p=argparse.ArgumentParser(description=__doc__);sub=p.add_subparsers(dest='command',required=True)
 e=sub.add_parser('emit');e.add_argument('archive',type=Path);e.add_argument('visual',type=Path);e.add_argument('corelog',type=Path);e.add_argument('engine',choices=ENGINES);e.add_argument('commit');e.add_argument('run');e.add_argument('attempt');e.add_argument('template',type=Path);e.add_argument('--universal',type=Path)
 a=sub.add_parser('aggregate');a.add_argument('commit');a.add_argument('run');a.add_argument('attempt');a.add_argument('receipts',nargs='+',type=Path)
 v=p.parse_args();result=emit(v.archive,v.visual,v.corelog,v.engine,v.commit,v.run,v.attempt,v.template,v.universal) if v.command=='emit' else aggregate([load(x.read_text()) for x in v.receipts],v.commit,v.run,v.attempt)
 print(json.dumps(result,sort_keys=True,ensure_ascii=False))
if __name__=='__main__':main()
