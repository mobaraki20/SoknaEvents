"""Disposable first-use installation only; interrupt the actual capture while
an independent synthetic DB connection holds a table lock. No product hooks."""
import hashlib,json,os,pwd,select,subprocess as sp,time
from pathlib import Path
assert os.geteuid()==0 and os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('SOKNA_DISPOSABLE_DB')=='YES'
root=Path('/var/lib/sokna-first-root');assert root.resolve()==root and not root.is_symlink()
cfg=json.loads((root/'config.json').read_text());assert cfg['db']['db_name']=='sokna_shared_qa' and cfg['db']['db_host']=='127.0.0.1' and cfg['db']['db_user']=='events_qa'
u=pwd.getpwnam('www-data');store=root/'backups';php=['php8.3'];as_worker={'user':u.pw_uid,'group':u.pw_gid,'extra_groups':[]}
sha=lambda p:hashlib.sha256(p.read_bytes()).hexdigest()
load=r'require $argv[1]."/core/TransactionCore.php";require $argv[1]."/core/Installer.php";require $argv[1]."/core/BackupWorker.php";'
def status():return json.loads(sp.check_output([*php,'-r',load+r'echo json_encode(\SoknaEvents\Recovery\BackupWorker::status($argv[1]),JSON_THROW_ON_ERROR);',str(root)],text=True,timeout=10,**as_worker))
assert status()['worker_active'] and not list(store.glob('work-*'))
# Age only existing synthetic automatic receipt scheduling metadata. No business
# records, archive bytes, schema, vault, credentials, or product flags change.
for p in store.glob('sokna-backup-*.skb.json'):
 r=json.loads(p.read_text())
 if r['kind']=='automatic':r['created_at']=min(r['created_at'],int(time.time())-22000);p.write_text(json.dumps(r))
before={p.name:sha(p) for p in store.iterdir() if p.is_file()};v=sha(root/'backup-vault.json')
blocker=sp.Popen([*php,'-r',load+r'$i=new \SoknaEvents\Install\Installer($argv[1]);$cfg=$i->readPrivate("config.json");$p=$i::connect($cfg["db"]);if($p->query("SELECT DATABASE()")->fetchColumn()!=="sokna_shared_qa")throw new RuntimeException("fixture only");$p->exec("LOCK TABLES reservations WRITE");echo "READY\n";fflush(STDOUT);fgets(STDIN);$p->exec("UNLOCK TABLES");',str(root)],stdin=sp.PIPE,stdout=sp.PIPE,stderr=sp.PIPE,text=True,**as_worker)
worker=None;abandoned=None
try:
 assert select.select([blocker.stdout],[],[],10)[0] and blocker.stdout.readline().strip()=='READY','synthetic table lock unavailable'
 worker=sp.Popen([*php,str(root/'core/backup-worker.php')],stdout=sp.PIPE,stderr=sp.PIPE,text=True,**as_worker)
 deadline=time.monotonic()+15
 while time.monotonic()<deadline:
  assert worker.poll() is None,'worker finished before capture interruption'
  work=list(store.glob('work-*'))
  if len(work)==1 and (work[0]/'reservations.rows').exists():abandoned=work[0];break
  time.sleep(.025)
 # This named file is opened inside actual BusinessSnapshot::capture, before
 # the SELECT on the table held by the independent connection. No hook or fake.
 assert abandoned is not None,'actual capture boundary not reached'
 assert status()['worker_status']=='running' and not status()['worker_active']
 worker.kill();worker.wait(timeout=10);assert worker.returncode==-9
 s=status();assert s['worker_status']=='interrupted' and not s['worker_active'] and s['automatic_export_available']
 assert {p.name:sha(p) for p in store.iterdir() if p.is_file()}==before and sha(root/'backup-vault.json')==v
 assert json.loads((root/'backup-worker.json').read_text())['status']=='running'
 assert abandoned.is_dir() and abandoned.stat().st_mode&0o077==0
 print('PASS actual database capture interrupted at reservations read; previous archive and receipts unchanged; no false success',flush=True)
finally:
 if worker is not None and worker.poll() is None:worker.kill();worker.wait(timeout=10)
 if blocker.poll() is None:blocker.stdin.write('\n');blocker.stdin.flush()
 blocker.wait(timeout=10)
assert blocker.returncode==0
# Exact abandoned synthetic workspace stays private and unadvertised. Remove it
# only in this test after proving it was created by the killed fixture process.
assert abandoned is not None and abandoned.parent==store and len(abandoned.name)==37
for p in abandoned.iterdir():assert p.is_file() and not p.is_symlink();p.unlink()
abandoned.rmdir()
r=sp.run([*php,str(root/'core/backup-worker.php')],capture_output=True,text=True,timeout=60,**as_worker);assert r.returncode==0 and r.stdout.strip()=='completed',(r.returncode,r.stdout,r.stderr)
s=status();assert s['worker_active'] and s['worker_status']=='completed' and s['automatic_export_available']
new=[p for p in store.glob('sokna-backup-*.skb.json') if p.name not in before];assert len(new)==1
side=json.loads(new[0].read_text());assert side['verified'] and side['kind']=='automatic' and sha(store/side['name'])==side['sha256']
assert sha(root/'backup-vault.json')==v and not list(store.glob('work-*'))
print('PASS independent later scheduled execution produces exact new verified receipt and returns to healthy status',flush=True)
