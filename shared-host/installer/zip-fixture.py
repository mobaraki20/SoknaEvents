#!/usr/bin/env python3
import os,hashlib,subprocess,sys,zipfile,base64,json
from pathlib import Path
local=os.environ.get('SOKNA_FACTORY_LOCAL_QA_COMMIT')
profile=os.environ.get('SOKNA_FACTORY_CONTROL','versioned-v2')
assert os.environ.get('SOKNA_DISPOSABLE_DB')=='YES' and ((not local and os.environ.get('GITHUB_ACTIONS')=='true') or (local and profile=='versioned-v3' and os.environ.get('GITHUB_ACTIONS')!='true'))
commit=local or os.environ['GITHUB_SHA'];seed=hashlib.sha256(('sokna-zip-disposable-fixture-v1:'+commit).encode()).hexdigest()
raw=subprocess.check_output(['php','-r','$k=sodium_crypto_sign_seed_keypair(hex2bin($argv[1]));echo sodium_crypto_sign_secretkey($k);',seed]);assert len(raw)==64
out=Path(sys.argv[1]);out.mkdir(mode=0o700,parents=True,exist_ok=True);keys=out/'fixture-keys.zip'
with zipfile.ZipFile(keys,'x') as z:
 z.writestr('OFFLINE-ONLY/ed25519-secret.key',raw)
 for kind,name in [('install','install-token.txt'),('recovery','update-recovery-key.txt')]:z.writestr(name,hashlib.sha256(('sokna-events-disposable-ci-v1:'+kind+':'+commit).encode()).hexdigest())
keys.chmod(0o600)
if len(sys.argv)>2 and sys.argv[2]=='build':
 env=os.environ|{('SOKNA_FACTORY_LOCAL_QA_COMMIT' if local else 'SOKNA_FACTORY_QA_COMMIT'):commit,'SOKNA_FACTORY_SCHEMA':os.environ.get('SOKNA_FACTORY_SCHEMA','allocation-v5'),'SOKNA_FACTORY_CONTROL':profile,'SOKNA_UPDATE_PUBLIC_KEY':base64.b64encode(raw[32:]).decode()}
 subprocess.run([sys.executable,'shared-host/installer/build.py',str(out/'inner')],env=env,check=True,stdout=subprocess.DEVNULL)
 if os.environ.get('SOKNA_INSTALLER_FORMAT')=='standalone-v3':
  subprocess.run([sys.executable,'shared-host/installer/package-zip.py',str(out/'inner/SOKNA-EVENTS-SHARED-HOST-FIRST-USE-QA.zip'),str(keys),'.',str(out/'setup.zip'),str(out/'inventory.json')],env=env,check=True)
  sys.exit(0)
 subprocess.run([sys.executable,'shared-host/installer/wrap.py',str(out/'inner/SOKNA-EVENTS-SHARED-HOST-FIRST-USE-QA.zip'),str(keys),'shared-host/installer/universal.php',str(out/'fixture.php')],check=True,stdout=subprocess.DEVNULL)
 subprocess.run([sys.executable,'shared-host/installer/package-zip.py',str(out/'fixture.php'),str(keys),'.',str(out/'setup.zip'),str(out/'inventory.json')],check=True)
