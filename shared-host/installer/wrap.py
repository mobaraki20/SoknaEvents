#!/usr/bin/env python3
"""Offline final step of existing SOKNA installer factory: wrap an accepted clean ZIP.
Never send owner archive, token or signing key to CI, logs, command arguments or webroot.
The original ZIP is not rebuilt; exact bytes are signed and encrypted using its install token.
Usage: python wrap.py accepted.zip owner-keys.zip universal.php /private/out/sokna-install.php
"""
import base64, hashlib, json, os, re, subprocess, sys, zipfile
from pathlib import Path

def sha(b):return hashlib.sha256(b).hexdigest()
def b64(b):return base64.b64encode(b).decode('ascii')
archive,owner,template,out=map(Path,sys.argv[1:]); raw=archive.read_bytes()
with zipfile.ZipFile(archive) as z, zipfile.ZipFile(owner) as k:
 m=json.loads(z.read('MANIFEST.json'));assert z.testzip() is None
 dirs=['private/releases','private/control-releases'] if m.get('control_profile')=='versioned-v2' else ['private/releases']
 assert set(z.namelist())==set(m['files'])|{'MANIFEST.json'}|{n+'/' for n in dirs}
 assert m['directories']==dirs and all(sha(z.read(n))==v['sha256'] and len(z.read(n))==v['bytes'] for n,v in m['files'].items())
 trust=z.read('private/release-trust.pub').decode('ascii');token=k.read('install-token.txt');secret=k.read('OFFLINE-ONLY/ed25519-secret.key')
 assert re.fullmatch(b'[a-f0-9]{64}',token) and sha(token)==json.loads(z.read('private/install-token.json'))['sha256']
 assert sha(k.read('update-recovery-key.txt'))==json.loads(z.read('private/update-recovery.json'))['sha256']
 assert len(secret)==64 and len(base64.b64decode(trust,validate=True))==32
 data={'raw':b64(raw),'token':token.decode(),'secret':b64(secret),'pk':trust,'archive_sha':sha(raw),'token_hash':sha(token)}
code=r'''$v=json_decode(stream_get_contents(STDIN),true,8,JSON_THROW_ON_ERROR);$s=base64_decode($v['secret'],true);$pk=base64_encode(sodium_crypto_sign_publickey_from_secretkey($s));if(!hash_equals($pk,$v['pk']))exit(3);$n=random_bytes(24);$key=hash('sha256',"sokna-universal-encryption-v1\0".$v['token'],true);$c=sodium_crypto_secretbox(base64_decode($v['raw'],true),$n,$key);$sig=sodium_crypto_sign_detached("sokna-universal-v1\0".$v['archive_sha']."\0".$v['token_hash']."\0".$n.$c,$s);echo json_encode(['NONCE'=>base64_encode($n),'CIPHERTEXT'=>base64_encode($c),'SIGNATURE'=>base64_encode($sig)],JSON_THROW_ON_ERROR);sodium_memzero($s);sodium_memzero($key);'''
r=subprocess.run(['php','-r',code],input=json.dumps(data).encode(),capture_output=True,check=True);values=json.loads(r.stdout);del data,secret,r
values.update(PUBLIC_KEY=trust,ARCHIVE_SHA=sha(raw),TOKEN_HASH=sha(token))
s=template.read_text()
for key,value in values.items():
 marker='@'+key+'@';assert s.count(marker)==1;s=s.replace(marker,value)
assert token.decode() not in s and not re.search(r'@[A-Z_]+@',s)
fd=os.open(out,os.O_WRONLY|os.O_CREAT|os.O_EXCL,0o600)
with os.fdopen(fd,'w') as f:f.write(s)
subprocess.run(['php','-l',str(out)],check=True)
print(json.dumps({'base_zip_sha256':sha(raw),'installer_sha256':sha(out.read_bytes()),'installer_bytes':out.stat().st_size,'base_payload_files':len(m['files']),'source_commit':m.get('source_commit'),'owner_trust_preserved':True,'owner_token_hash_preserved':True,'plaintext_zip_on_web':False},indent=2))
