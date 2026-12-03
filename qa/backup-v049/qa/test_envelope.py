import json,secrets,tempfile,sys
from pathlib import Path
sys.path.insert(0,str(Path(__file__).resolve().parents[1]/'src'))
from backup_lab import *
checks=[]
def check(n,ok):checks.append({'name':n,'passed':bool(ok)});assert ok,n
def rejects(n,f):
    try:f()
    except Exception:check(n,True);return
    check(n,False)
key=secrets.token_bytes(32);dump=b'PGDMP synthetic bytes, not a real dump';media={'cover.png':b'fixture pixels','logo.png':b'fixture logo'};meta={'scope':'synthetic-ci-only'}
try:
    blob=encode(dump,media,meta,key);m,d,files=decode(blob,key)
    check('round trip dump',d==dump);check('round trip media',files==media);check('manifest hashes',m['media']['cover.png']==descriptor(media['cover.png']));check('fresh nonce',blob!=encode(dump,media,meta,key));check('plaintext not in envelope',dump not in blob and media['cover.png'] not in blob)
    rejects('wrong key',lambda:decode(blob,secrets.token_bytes(32)));rejects('tamper',lambda:decode(blob[:-1]+bytes([blob[-1]^1]),key));rejects('truncation',lambda:decode(blob[:-10],key));rejects('traversal rejected',lambda:encode(dump,{'../x':b'x'},meta,key));rejects('scope required',lambda:encode(dump,media,{},key));rejects('invalid dump marker',lambda:encode(b'not dump',media,meta,key))
    with tempfile.TemporaryDirectory() as td:
        dest=Path(td)/'restore';restore_files(blob,key,dest);check('isolated restore exact',(dest/'database.dump').read_bytes()==dump and (dest/'media/cover.png').read_bytes()==media['cover.png']);rejects('no overwrite',lambda:restore_files(blob,key,dest));check('private output mode',(dest/'database.dump').stat().st_mode&0o077==0)
finally:
    out={'scope':'synthetic byte envelope only; not a PostgreSQL dump test','checks':checks,'all_pass':len(checks)==14 and all(c['passed'] for c in checks)};(Path(__file__).parent/'envelope-results.json').write_text(json.dumps(out,indent=2));print(json.dumps(out))
