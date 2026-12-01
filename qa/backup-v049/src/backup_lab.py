"""Bounded, in-memory encrypted envelope for disposable CI fixtures ONLY.
Not a production backup tool; no live data, vault, keys or DB credentials.
"""
import base64, hashlib, json, os, re, secrets, tempfile
from pathlib import Path
from cryptography.hazmat.primitives.ciphers.aead import AESGCM
MAGIC=b'SOKNA-QA-BACKUP-1\0'; LIMIT=16*1024*1024; MAX_MEDIA=32; MAX_OBJECT=1024*1024
KEY_RE=re.compile(r'[a-z0-9][a-z0-9._-]{0,100}\Z')
def require(ok,code):
    if not ok: raise ValueError(code)
def digest(b):return hashlib.sha256(b).hexdigest()
def canon(v):return json.dumps(v,ensure_ascii=False,sort_keys=True,separators=(',',':'),allow_nan=False).encode()
def descriptor(b):return {'size':len(b),'sha256':digest(b)}
def encode(dump,media,metadata,key):
    require(isinstance(key,bytes) and len(key)==32,'KEY');require(isinstance(dump,bytes) and dump.startswith(b'PGDMP') and len(dump)<=8*1024*1024,'DUMP')
    require(type(media) is dict and len(media)<=MAX_MEDIA,'MEDIA_COUNT')
    for n,b in media.items():require(type(n) is str and KEY_RE.fullmatch(n) and type(b) is bytes and 0<len(b)<=MAX_OBJECT,'MEDIA')
    require(type(metadata) is dict and metadata.get('scope')=='synthetic-ci-only','SCOPE')
    manifest={'format':1,'metadata':metadata,'database':descriptor(dump),'media':{n:descriptor(b) for n,b in media.items()}}
    payload=canon({'manifest':manifest,'dump':base64.b64encode(dump).decode(),'media':{n:base64.b64encode(b).decode() for n,b in media.items()}})
    require(len(payload)<=LIMIT,'SIZE');nonce=secrets.token_bytes(12);return MAGIC+nonce+AESGCM(key).encrypt(nonce,payload,MAGIC)
def decode(blob,key):
    require(type(blob) is bytes and blob.startswith(MAGIC) and len(blob)<=LIMIT+len(MAGIC)+28,'FORMAT')
    require(type(key) is bytes and len(key)==32,'KEY')
    offset=len(MAGIC);v=json.loads(AESGCM(key).decrypt(blob[offset:offset+12],blob[offset+12:],MAGIC))
    require(type(v) is dict and set(v)=={'manifest','dump','media'},'PAYLOAD');m=v['manifest'];require(type(m) is dict and set(m)=={'format','metadata','database','media'} and m['format']==1,'MANIFEST')
    require(m['metadata'].get('scope')=='synthetic-ci-only','SCOPE');dump=base64.b64decode(v['dump'],validate=True)
    require(dump.startswith(b'PGDMP') and len(dump)<=8*1024*1024 and descriptor(dump)==m['database'],'DUMP_INTEGRITY')
    require(type(v['media']) is dict and len(v['media'])<=MAX_MEDIA and set(v['media'])==set(m['media']),'MEDIA_SET')
    media={}
    for n,s in v['media'].items():
        require(KEY_RE.fullmatch(n),'MEDIA_PATH');b=base64.b64decode(s,validate=True);require(0<len(b)<=MAX_OBJECT and descriptor(b)==m['media'][n],'MEDIA_INTEGRITY');media[n]=b
    return m,dump,media
def restore_files(blob,key,dest):
    """Restore only to a newly-created private workspace, never overwrite."""
    m,dump,media=decode(blob,key);dest=Path(dest);require(dest.is_absolute() and not dest.exists() and not dest.is_symlink(),'DESTINATION');dest.mkdir(mode=0o700)
    try:
        (dest/'media').mkdir(mode=0o700)
        for p,b in [(dest/'database.dump',dump),(dest/'manifest.json',canon(m))]+[(dest/'media'/n,b) for n,b in media.items()]:
            with p.open('xb') as f:os.fchmod(f.fileno(),0o600);f.write(b);f.flush();os.fsync(f.fileno())
        for p in (dest/'media',dest,dest.parent):
            fd=os.open(p,os.O_RDONLY|os.O_DIRECTORY);os.fsync(fd);os.close(fd)
    except Exception:
        # Incomplete workspace remains quarantined, never promoted automatically.
        raise
    return m
