#!/usr/bin/env python3
"""Real ENOSPC acceptance for the installed update Slots and automatic backup
worker. Uses only a cloned disposable CI root/database and ext4 loop volumes."""
import hashlib,json,os,pwd,shutil,subprocess,sys,tempfile,time,threading,zipfile,errno
from pathlib import Path

assert os.environ.get("GITHUB_ACTIONS")=="true" and os.environ.get("SOKNA_DISPOSABLE_DB")=="YES"
assert os.geteuid()==0
temp=Path(os.environ["RUNNER_TEMP"]).resolve()
receipt_path=temp/"enospc-product-receipt.json"
db_container=os.environ["DB_CONTAINER"]
source=Path("/var/lib/sokna-first-root")
root=Path("/var/lib/sokna-first-enospc")
uid=pwd.getpwnam("www-data").pw_uid;gid=pwd.getpwnam("www-data").pw_gid
root_password="disposable-root-only"
db_name="sokna_enospc_qa"
data={"format":1,"source_commit":os.environ["GITHUB_SHA"],"run_id":os.environ["GITHUB_RUN_ID"],
      "engine":os.environ.get("FACTORY_ENGINE","matrix-engine"),"run_attempt":os.environ["GITHUB_RUN_ATTEMPT"],"synthetic_only":True,
      "production_authorized":False,"status":"BLOCKED","checks":{}}
mounts=[]
def save():
    receipt_path.write_text(json.dumps(data,sort_keys=True,indent=2)+"\n")
    receipt_path.chmod(0o644)
def run(args,**kw):
    return subprocess.run(list(map(str,args)),text=True,capture_output=True,**kw)
def must(ok,label,detail=None):
    if not ok: raise AssertionError(label+((": "+str(detail)) if detail is not None else ""))
    data["checks"][label]="PASS"
def block(reason):
    data["status"]="BLOCKED";data["reason"]=reason;save()
    print("BLOCKED:",reason,flush=True)
    raise SystemExit(2)
def chown_tree(path):
    for p in [path,*path.rglob("*")]:
        os.chown(p,uid,gid,follow_symlinks=False)
def hash_file(path):
    h=hashlib.sha256()
    with open(path,"rb") as f:
        for b in iter(lambda:f.read(1024*1024),b""):h.update(b)
    return h.hexdigest()
def ext4_mount(target,label,size=134217728):
    host_type=run(["findmnt","-n","-o","FSTYPE","--target",temp]).stdout.strip()
    host_free=shutil.disk_usage(temp).free
    if host_type in ("overlay","tmpfs") or host_free<2*1024**3:
        block("runner host filesystem type/free-space precondition failed: "+host_type+"/"+str(host_free))
    target=Path(target);stage=Path(tempfile.mkdtemp(prefix="sokna-enospc-copy-"))/"contents"
    shutil.copytree(target,stage,symlinks=False)
    for p in stage.rglob("*"):
        if p.is_symlink(): block("symlink in disposable private directory")
    # The original directory is disposable; preserve its bytes in staging,
    # then empty it before mounting the independent ext4 volume over it.
    for child in list(target.iterdir()):
        if child.is_symlink(): block("symlink in disposable mountpoint")
        if child.is_dir(): shutil.rmtree(child)
        else: child.unlink()
    target.rmdir();target.mkdir(mode=0o700)
    image=temp/(label+".img");loop=None;mounted=False
    try:
        run(["fallocate","-l",str(size),image],check=True)
        loop=run(["losetup","--find","--show",image],check=True).stdout.strip()
        run(["mkfs.ext4","-F","-m","0",loop],check=True)
        run(["mount","-t","ext4","-o","nodev,nosuid,noexec",loop,target],check=True)
        mounted=True
        fs=run(["findmnt","-n","-o","FSTYPE,SOURCE","--target",target],check=True).stdout.split()
        must(len(fs)==2 and fs[0]=="ext4" and fs[1]==loop,label+"_independent_ext4")
        os.chmod(target,0o700)
        for p in stage.iterdir():
            dest=target/p.name
            if p.is_dir():shutil.copytree(p,dest,symlinks=False)
            else:shutil.copy2(p,dest)
        chown_tree(target)
        shutil.rmtree(stage.parent)
        must(shutil.disk_usage(temp).free>=2*1024**3,label+"_host_margin_ge_2GiB")
        entry={"target":str(target),"image":str(image),"loop":loop,"mounted":mounted}
        mounts.append(entry)
        return entry
    except Exception:
        if mounted:subprocess.run(["umount",str(target)],capture_output=True)
        if loop:subprocess.run(["losetup","-d",loop],capture_output=True)
        if image.exists():image.unlink()
        shutil.rmtree(stage.parent,ignore_errors=True)
        raise
def unmount(entry):
    subprocess.run(["umount",entry["target"]],check=True,capture_output=True,text=True)
    subprocess.run(["losetup","-d",entry["loop"]],check=True,capture_output=True,text=True)
    Path(entry["image"]).unlink(missing_ok=True)
    mounts.remove(entry)
def reserve_free(directory,leave_bytes,name):
    free=shutil.disk_usage(directory).free
    size=free-leave_bytes
    if size<4096:raise RuntimeError("insufficient volume capacity for controlled reserve")
    p=Path(directory)/name
    fd=os.open(p,os.O_CREAT|os.O_EXCL|os.O_RDWR,0o600)
    try:os.posix_fallocate(fd,0,size);os.fsync(fd)
    finally:os.close(fd)
    os.chown(p,uid,gid)
    return p
def filler_after(predicate,directory,name,timeout=30):
    state={"started":False,"errno":None,"bytes":0,"error":None}
    deadline=time.monotonic()+timeout
    while time.monotonic()<deadline and not predicate():
        time.sleep(.002)
    if not predicate():
        state["error"]="product did not reach expected write boundary"
        return state
    p=Path(directory)/name
    fd=os.open(p,os.O_CREAT|os.O_EXCL|os.O_WRONLY,0o600)
    try:
        state["started"]=True
        block=b"E"*65536
        while True:
            try:
                n=os.write(fd,block)
                if n<=0:raise OSError(errno.EIO,"zero write")
                state["bytes"]+=n
            except OSError as e:
                state["errno"]=e.errno
                if e.errno==errno.ENOSPC:break
                state["error"]=str(e);break
        os.fsync(fd)
    finally:os.close(fd)
    os.chown(p,uid,gid)
    return state
def php_as_worker(code,*args):
    p=root/"qa-enospc-driver.php";p.write_text(code);p.chmod(0o600);os.chown(p,uid,gid)
    return subprocess.run(["sudo","-u","www-data","php8.3",str(p),*map(str,args)],text=True,capture_output=True,timeout=120)
def stage_code():
    return r'''<?php
require $argv[1].'/control/Slots.php';
$lock=\SoknaEvents\Update\Slots::runtimeLock($argv[1],true);$rc=0;
try{$s=(new \SoknaEvents\Update\Slots($argv[1]))->stage($argv[2]);echo json_encode($s,JSON_THROW_ON_ERROR);}
catch(Throwable $e){fwrite(STDERR,"STAGE_ERROR:".$e->getMessage()."\n");$rc=42;}
finally{flock($lock,LOCK_UN);fclose($lock);}
exit($rc);'''
def rollback_code():
    return r'''<?php
require $argv[1].'/control/Slots.php';
$lock=\SoknaEvents\Update\Slots::runtimeLock($argv[1],true);
try{$s=(new \SoknaEvents\Update\Slots($argv[1]))->rollback();echo json_encode($s,JSON_THROW_ON_ERROR);}
finally{flock($lock,LOCK_UN);fclose($lock);}'''
def worker_code():
    return r'''<?php
require $argv[1].'/core/TransactionCore.php';
require $argv[1].'/core/Installer.php';
require $argv[1].'/core/BackupWorker.php';
try{$s=\SoknaEvents\Recovery\BackupWorker::run($argv[1]);echo $s."\n";}
catch(Throwable $e){fwrite(STDERR,"WORKER_ERROR:".$e->getMessage()."\n");exit(42);}'''
try:
    if not source.is_dir():block("installed synthetic source root unavailable")
    # Clone the existing CI database and private root; no source DB or root is mutated.
    env=os.environ.copy();env["MYSQL_PWD"]=root_password
    q=run(["docker","exec","-e","MYSQL_PWD="+root_password,db_container,"mysql","-uroot","-e",
           f"CREATE DATABASE {db_name}; GRANT ALL ON {db_name}.* TO 'events_qa'@'%';"])
    if q.returncode: block("could not create disposable ENOSPC database: "+q.stderr[-500:])
    dump=run(["docker","exec","-e","MYSQL_PWD="+root_password,db_container,"mysqldump","-uroot",
              "--single-transaction","--skip-lock-tables","--quick","--hex-blob","sokna_shared_qa"])
    if dump.returncode: block("could not export synthetic CI fixture database: "+dump.stderr[-500:])
    imp=subprocess.run(["docker","exec","-i","-e","MYSQL_PWD="+root_password,db_container,"mysql","-uroot",db_name],
                        input=dump.stdout,text=True,capture_output=True)
    if imp.returncode: block("could not clone synthetic CI fixture database: "+imp.stderr[-500:])
    shutil.copytree(source,root,symlinks=False)
    cfg=json.loads((root/"config.json").read_text())
    must(cfg["db"]["db_name"]=="sokna_shared_qa","source_database_identity")
    cfg["db"]["db_name"]=db_name
    (root/"config.json").write_text(json.dumps(cfg));(root/"config.json").chmod(0o600)
    chown_tree(root);os.chmod(root,0o700)

    # UPD-01: actual signed archive; ext4 free space initially satisfies the
    # product's disk_free_space preflight, then a concurrent writer consumes it
    # only after the product has created and begun writing its .stage directory.
    release=root/"releases"
    must(release.is_dir() and not any(release.iterdir()),"update_fixture_starts_at_baseline")
    signer=temp/"qa-signing.key"
    must(signer.is_file(),"disposable_signing_key_available")
    unsigned=temp/"enospc-update-unsigned.zip";signed=temp/"enospc-update-signed.zip"
    envbuild=os.environ.copy();envbuild["SOKNA_COMPONENT_ROOT"]=str(root)
    b=run(["php8.3","shared-host/update/build-code.php",root/"core","baseline","qa-core-two","1",signer,unsigned],env=envbuild)
    if b.returncode:raise RuntimeError("signed update fixture build failed: "+b.stderr[-1000:])
    fr=run(["python","shared-host/factory/receipt.py","freeze-update",unsigned,signed])
    if fr.returncode:raise RuntimeError("signed update freeze failed: "+fr.stderr[-1000:])
    with zipfile.ZipFile(signed) as z:
        manifest=json.loads(z.read("manifest.json"));raw=z.read("manifest.json");sig=z.read("manifest.sig")
    expected=len(raw)+len(sig)+sum(v["bytes"] for v in manifest["files"].values())
    for catalog in manifest.get("components",{}).values():
        expected+=sum(v["bytes"] for v in catalog.values())
    pkg=root/"enospc-update.zip";shutil.copy2(signed,pkg);pkg.chmod(0o600);os.chown(pkg,uid,gid)
    relfs=ext4_mount(release,"sokna-enospc-releases")
    reserve=reserve_free(release,expected+2*1024*1024,".qa-reserve")
    free_before=shutil.disk_usage(release).free
    must(free_before>=expected+1024*1024,"update_preflight_has_required_free_space",
         {"free":free_before,"required":expected+1024*1024})
    state_before=hash_file(root/"release-state.json")
    baseline_before=hash_file(root/"core/PortableWeb.php")
    stage_driver=root/"qa-enospc-stage-driver.php"
    stage_driver.write_text(stage_code());stage_driver.chmod(0o600);os.chown(stage_driver,uid,gid)
    stage_proc=subprocess.Popen(["sudo","-u","www-data","php8.3",str(stage_driver),str(root),str(pkg)],
                                text=True,stdout=subprocess.PIPE,stderr=subprocess.PIPE)
    def stage_boundary():
        for d in release.glob(".stage-*"):
            core=d/"core"
            if core.is_dir() and any(p.is_file() and p.stat().st_size>0 for p in core.iterdir()):
                return True
        return False
    fill=filler_after(stage_boundary,release,".qa-enospc-filler",timeout=30)
    out,err=stage_proc.communicate(timeout=120)
    data["update"]={"filler_errno":fill["errno"],"filler_bytes":fill["bytes"],"boundary_reached":fill["started"],
                    "product_returncode":stage_proc.returncode,"product_stdout":out.strip()[-300:],
                    "product_error":err.strip()[-500:],"free_before":free_before,
                    "preflight_required":expected+1024*1024}
    must(fill["errno"]==errno.ENOSPC and fill["started"],"update_kernel_returns_real_ENOSPC",fill)
    must(stage_proc.returncode==42 and ("STAGE_ERROR:write" in err or "STAGE_ERROR:stage publish" in err),
         "update_product_write_or_publish_fails_closed_on_ENOSPC",err[-500:])
    must(hash_file(root/"release-state.json")==state_before,"update_does_not_publish_false_success")
    must(hash_file(root/"core/PortableWeb.php")==baseline_before,"update_preserves_previous_core")
    must(not (release/"qa-core-two").exists() and not list(release.glob(".stage-*")),
         "update_removes_incomplete_candidate")
    filler=release/".qa-enospc-filler";filler.unlink(missing_ok=True);reserve.unlink(missing_ok=True)
    must(shutil.disk_usage(release).free>=expected+1024*1024,"update_space_restored_before_retry")
    retry=php_as_worker(stage_code(),root,pkg)
    must(retry.returncode==0,"update_retries_after_space_returns",retry.stderr[-500:])
    st=json.loads((root/"release-state.json").read_text())
    must(st["phase"]=="staged" and st["candidate"]=="qa-core-two" and st["high_water"]==1,
         "update_retry_stages_exact_signed_candidate",st)
    rb=php_as_worker(rollback_code(),root)
    must(rb.returncode==0,"update_staged_retry_can_be_safely_cancelled",rb.stderr[-500:])
    st=json.loads((root/"release-state.json").read_text())
    must(st["phase"]=="ready" and st["current"]=="baseline" and st["candidate"] is None,
         "update_retry_returns_to_healthy_baseline",st)
    unmount(relfs)

    # SYS-02: mount a separate ext4 backup volume, preserve the last verified
    # automatic point, then consume remaining blocks during the real DB snapshot.
    store=root/"backups"
    old_receipts=[json.loads(p.read_text()) for p in store.glob("*.skb.json")]
    old_auto=next((r for r in old_receipts if r["kind"]=="automatic"),None)
    must(old_auto is not None,"existing_verified_automatic_backup_available")
    old_archive=store/old_auto["name"];old_sha=hash_file(old_archive)
    must(old_sha==old_auto["sha256"],"previous_automatic_archive_hash_valid")
    bkupfs=ext4_mount(store,"sokna-enospc-backups")
    side=store/(old_auto["name"]+".json")
    old_auto["created_at"]=int(time.time())-22000
    side.write_text(json.dumps(old_auto));side.chmod(0o600);os.chown(side,uid,gid)
    leave=max(16384,min(65536,old_auto["bytes"]//4))
    reserve2=reserve_free(store,leave,".qa-worker-reserve")
    free_before=shutil.disk_usage(store).free
    must(free_before>=leave-4096 and free_before<=leave+65536,"worker_volume_is_physically_limited",
         {"free":free_before,"target":leave})
    before_files={p.name:hash_file(p) for p in store.iterdir() if p.is_file() and p.name!=".qa-worker-reserve"}
    old_marker=(root/"backup-worker-scratch.json").exists()
    worker_driver=root/"qa-enospc-worker-driver.php"
    worker_driver.write_text(worker_code());worker_driver.chmod(0o600);os.chown(worker_driver,uid,gid)
    worker_proc=subprocess.Popen(["sudo","-u","www-data","php8.3",str(worker_driver),str(root)],
                                 text=True,stdout=subprocess.PIPE,stderr=subprocess.PIPE)
    def worker_boundary():
        for d in store.glob("work-*"):
            if d.is_dir() and any(p.is_file() and p.stat().st_size>0 for p in d.glob("*.rows")):
                return True
        return False
    fill2=filler_after(worker_boundary,store,".qa-worker-filler",timeout=30)
    out2,err2=worker_proc.communicate(timeout=120)
    data["worker"]={"filler_errno":fill2["errno"],"filler_bytes":fill2["bytes"],"boundary_reached":fill2["started"],
                    "product_returncode":worker_proc.returncode,"product_error":err2.strip()[-500:],
                    "previous_archive_sha256":old_sha,"previous_archive_bytes":old_auto["bytes"],
                    "free_before":free_before,"free_target":leave}
    must(fill2["errno"]==errno.ENOSPC and fill2["started"],"worker_kernel_returns_real_ENOSPC",fill2)
    must(worker_proc.returncode==42 and "WORKER_ERROR:" in err2,"worker_reports_real_capture_failure",err2[-500:])
    must(hash_file(old_archive)==old_sha,"worker_preserves_last_good_automatic_backup")
    must((root/"backup-worker.json").is_file() and json.loads((root/"backup-worker.json").read_text())["status"]=="failed",
         "worker_failure_is_durably_identifiable")
    after_fail={p.name:hash_file(p) for p in store.iterdir() if p.is_file() and p.name not in (".qa-worker-reserve",".qa-worker-filler")}
    must(after_fail==before_files,"worker_does_not_publish_partial_backup_or_mutate_existing_receipts",
         {"before":sorted(before_files),"after":sorted(after_fail)})
    must(not list(store.glob("work-*")),"worker_cleans_incomplete_plaintext_workspace")
    filler2=store/".qa-worker-filler";filler2.unlink(missing_ok=True);reserve2.unlink(missing_ok=True)
    retry_worker=php_as_worker(worker_code(),root)
    must(retry_worker.returncode==0 and retry_worker.stdout.strip()=="completed",
         "worker_retries_safely_after_space_returns",retry_worker.stderr[-500:])
    receipts_after=[json.loads(p.read_text()) for p in store.glob("*.skb.json")]
    new_auto=next((r for r in receipts_after if r["kind"]=="automatic" and r["name"]!=old_auto["name"]),None)
    must(new_auto is not None and new_auto["verified"] is True,"worker_retry_creates_new_verified_automatic_receipt")
    new_file=store/new_auto["name"]
    must(hash_file(new_file)==new_auto["sha256"] and new_file.stat().st_mode&0o777==0o600,
         "worker_retry_archive_bytes_and_permissions_verified")
    must(hash_file(old_archive)==old_sha,"worker_retry_preserves_previous_good_backup")
    must(not list(store.glob("work-*")) and not (root/"backup-worker-scratch.json").exists(),
         "worker_retry_removes_only_tracked_scratch")
    data["worker"]["new_archive_sha256"]=new_auto["sha256"]
    data["worker"]["new_archive_bytes"]=new_auto["bytes"]
    data["worker"]["old_archive_preserved"]=True
    must(json.loads((root/"backup-worker.json").read_text())["status"]=="completed",
         "worker_retry_heartbeat_completed")
    unmount(bkupfs)
    data["status"]="PASS_REAL_ENOSPC_UPD01_SYS02"
    data["note"]="Both product paths encountered kernel ENOSPC on independent ext4 loop filesystems; retries succeeded after capacity was restored."
    print("PASS: UPD-01 and SYS-02 real ENOSPC and safe retry",flush=True)
except SystemExit:
    raise
except Exception as e:
    data["status"]="FAIL"
    data["error"]=type(e).__name__+": "+str(e)
    print("FAIL:",data["error"],flush=True)
    raise
finally:
    for m in list(mounts):
        try:unmount(m)
        except Exception as e:data.setdefault("cleanup_errors",[]).append(str(e))
    save()
