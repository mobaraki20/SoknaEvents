#!/usr/bin/env python3
"""Verify whether this disposable GitHub-hosted runner can mount a real ext4
loop filesystem and reach kernel ENOSPC. This is capability discovery only;
it never substitutes a simulated error for product acceptance."""
import json, os, platform, shutil, subprocess, time
from pathlib import Path

temp=Path(os.environ["RUNNER_TEMP"]).resolve()
receipt=temp/"enospc-runner-probe.json"
data={"format":1,"purpose":"runner_capability_only_not_product_acceptance",
      "run_id":os.environ.get("GITHUB_RUN_ID"),"commit":os.environ.get("GITHUB_SHA"),
      "runner_name":os.environ.get("RUNNER_NAME"),"os":platform.platform(),
      "kernel":platform.release(),"status":"BLOCKED","checks":{}}
def save():
    receipt.write_text(json.dumps(data,sort_keys=True,indent=2)+"\n")
    receipt.chmod(0o600)
def cmd(args,check=True):
    return subprocess.run(args,text=True,capture_output=True,check=check)
def blocked(reason):
    data["reason"]=reason
    save()
    print("BLOCKED:",reason,flush=True)
    raise SystemExit(0)

if os.geteuid()!=0:
    blocked("probe requires the existing GitHub runner's sudo/root context")
fstype=cmd(["findmnt","-n","-o","FSTYPE","--target",str(temp)]).stdout.strip()
free=shutil.disk_usage(temp).free
data["host_filesystem_type"]=fstype
data["host_free_bytes_before"]=free
data["checks"]["host_margin_ge_2GiB"]=free>=2*1024**3
data["checks"]["host_fs_not_overlay_or_tmpfs"]=fstype not in ("overlay","tmpfs")
if free<2*1024**3:
    blocked("runner host filesystem has less than 2 GiB free")
if fstype in ("overlay","tmpfs"):
    blocked("runner temporary path is backed by overlay/tmpfs")
for name in ("losetup","mkfs.ext4","mount","umount","findmnt"):
    data["checks"]["tool_"+name]=shutil.which(name) is not None
    if not shutil.which(name):
        blocked("required system utility unavailable: "+name)
if not Path("/dev/loop-control").exists():
    blocked("/dev/loop-control is unavailable")
image=temp/"sokna-enospc-loop.img"
mnt=temp/"sokna-enospc-loop-mount"
loop=None
mounted=False
try:
    mnt.mkdir(mode=0o700,exist_ok=True)
    cmd(["fallocate","-l","67108864",str(image)])
    loop=cmd(["losetup","--find","--show",str(image)]).stdout.strip()
    data["loop_device"]=loop
    cmd(["mkfs.ext4","-F","-m","0",loop])
    cmd(["mount","-t","ext4","-o","nodev,nosuid,noexec",loop,str(mnt)])
    mounted=True
    fs=cmd(["findmnt","-n","-o","FSTYPE,SOURCE","--target",str(mnt)]).stdout.strip().split()
    data["mounted_filesystem_type"]=fs[0] if fs else None
    data["mounted_source"]=fs[1] if len(fs)>1 else None
    data["checks"]["independent_ext4_mount"]=bool(fs and fs[0]=="ext4" and fs[1]==loop)
    if not data["checks"]["independent_ext4_mount"]:
        blocked("loop mount did not resolve to an independent ext4 filesystem")
    written=0
    target=mnt/"fill.bin"
    fd=os.open(target,os.O_WRONLY|os.O_CREAT|os.O_EXCL,0o600)
    try:
        block=b"SOKNA-ENOSPC-PROBE\n"+(b"x"*(1024*1024-19))
        while True:
            try:
                n=os.write(fd,block)
                if n<=0: raise OSError("zero-length write")
                written+=n
            except OSError as e:
                data["write_errno"]=e.errno
                data["write_error"]=str(e)
                if e.errno!=28: raise
                break
        os.fsync(fd)
    finally:
        os.close(fd)
    data["bytes_written_before_enospc"]=written
    data["checks"]["kernel_enospc_errno_28"]=data.get("write_errno")==28
    data["host_free_bytes_after"]=shutil.disk_usage(temp).free
    data["checks"]["host_margin_ge_2GiB_after"]=data["host_free_bytes_after"]>=2*1024**3
    if not data["checks"]["kernel_enospc_errno_28"]:
        raise RuntimeError("filesystem did not return kernel ENOSPC errno 28")
    if not data["checks"]["host_margin_ge_2GiB_after"]:
        raise RuntimeError("host free-space safety margin fell below 2 GiB")
    data["status"]="PASS_RUNNER_CAPABILITY_ONLY"
    data["note"]="A real ext4 loop filesystem reached errno 28; UPD-01/SYS-02 product behavior is not yet tested."
    print("PASS: real ext4 loop filesystem reached ENOSPC errno 28",flush=True)
except SystemExit:
    raise
except Exception as e:
    data["status"]="BLOCKED"
    data["reason"]=type(e).__name__+": "+str(e)
    print("BLOCKED:",data["reason"],flush=True)
finally:
    if mounted:
        subprocess.run(["umount",str(mnt)],capture_output=True,text=True)
    if loop:
        subprocess.run(["losetup","-d",loop],capture_output=True,text=True)
    if image.exists():
        image.unlink()
    if mnt.exists():
        try: mnt.rmdir()
        except OSError: pass
    save()
