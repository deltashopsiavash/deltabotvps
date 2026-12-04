#!/usr/bin/env python3
"""Install reviewed tracked bot files; never delete the live tree or copy runtime secrets."""
import os, sys, re, json, shutil, pathlib, subprocess, tempfile, gzip, stat, importlib.util
from pathlib import Path
import time
def run(args, **kw):
    return subprocess.run(args, check=True, **kw)
def allowed(rel):
    p=Path(rel)
    if p.is_absolute() or any(x in ('.','..') or x.startswith('.') for x in p.parts):
        return False
    if p.parts[0] in ('tests','docs','install','vpsbot','gateway'):
        return False
    if p.name in ('baseInfo.php','baseInfo.sample.php','createDB.php','updateShareConfig.php','tempCookie.txt','temp.txt','messagedelta.json'):
        return False
    if any(x in ('npv_public_keys','npv_devices','npvs_tmp','npvtsub_tmp','__pycache__','backups') for x in p.parts):
        return False
    if p.parts[0]=='phpqrcode' and ('cache' in p.parts or p.suffix!='.php'):
        return False
    return p.suffix.lower() in ('.php','.sh','.py','.go','.css','.js','.html','.sql','.png','.jpg','.jpeg','.ttf','.svg') or rel=='tools/npvtsub-maker'
def preserve_existing(rel):
    # Existing custom images, fonts and other branding are runtime-owned.
    return Path(rel).suffix.lower() in ('.png','.jpg','.jpeg','.ttf','.svg')
def safe_dest(live, rel):
    p=live
    parts=Path(rel).parts
    for i,part in enumerate(parts):
        p=p/part
        if p.is_symlink(): raise RuntimeError('LOCAL_SYMLINK: '+rel)
        if i<len(parts)-1 and p.exists() and not p.is_dir(): raise RuntimeError('LOCAL_NOT_DIRECTORY: '+rel)
    if p.exists() and not p.is_file(): raise RuntimeError('LOCAL_NOT_FILE: '+rel)
    return p
def candidates(src,live):
    raw=run(['git','-C',str(src),'ls-files','-z'],stdout=subprocess.PIPE).stdout
    out=[]
    for rel in raw.decode('utf-8').split('\0'):
        if not rel or not allowed(rel): continue
        p=src/rel
        if not p.is_file() or p.is_symlink(): raise RuntimeError('SOURCE_NOT_FILE: '+rel)
        dst=safe_dest(live,rel)
        if dst.exists() and (preserve_existing(rel) or p.read_bytes()==dst.read_bytes()): continue
        out.append(rel)
    # Install dependencies before config and webhook.
    return sorted(out,key=lambda r:(r in ('config.php','bot.php'),r=='bot.php',r))
def worker_script(exe, argv, cwd, live):
    # Inspect the real executable and individual argv entries, not a shell
    # wrapper containing a PHP command as text. Never print arguments/tokens.
    if not re.fullmatch(r'php(?:[0-9]+(?:\.[0-9]+)*)?(?: \(deleted\))?',Path(exe).name):
        return None
    for arg in argv[1:]:
        if not arg.endswith('.php') or arg.startswith('-'):
            continue
        path=Path(arg)
        if not path.is_absolute(): path=Path(cwd)/path
        path=Path(os.path.normpath(path))
        try: return str(path.relative_to(live))
        except ValueError: continue
    return None

def active_workers(live):
    jobs=[]
    for proc in Path('/proc').iterdir():
        if not proc.name.isdigit(): continue
        try:
            exe=os.readlink(proc/'exe')
            argv=[os.fsdecode(a) for a in (proc/'cmdline').read_bytes().split(b'\0') if a]
            cwd=os.readlink(proc/'cwd')
            script=worker_script(exe,argv,cwd,live)
            if script: jobs.append((int(proc.name),script))
        except (FileNotFoundError,ProcessLookupError,PermissionError,NotADirectoryError):
            continue
    return sorted(jobs)

def wait_for_workers(live,timeout=360,scan=active_workers):
    deadline=time.monotonic()+timeout
    previous=None
    next_report=0
    while True:
        jobs=scan(live)
        if not jobs: return True
        now=time.monotonic()
        if jobs!=previous or now>=next_report:
            print('DELTA_WAITING_FOR_WORKERS: '+', '.join('%s (PID %d)'%(name,pid) for pid,name in jobs),flush=True)
            previous=jobs;next_report=now+15
        if now>=deadline: return False
        time.sleep(min(2,max(0,deadline-now)))

def wait_workers(src,live,b):
    if not wait_for_workers(live):
        raise RuntimeError('DELTA_BOT_WORKER_TIMEOUT; no processes killed, no files installed')
    print('DELTA_WORKERS_DRAINED',flush=True)

def check_workers(src,live,b):
    if not wait_for_workers(live,0):
        raise RuntimeError('DELTA_WORKER_APPEARED; releasing guard before retry')

def preflight(src,live,b):
    files=candidates(src,live)
    for rel in files:
        p=src/rel
        if p.suffix=='.php': run(['php','-l',str(p)],stdout=subprocess.DEVNULL)
        elif p.suffix=='.sh': run(['bash','-n',str(p)])
        elif p.suffix=='.py': compile(p.read_bytes(),str(p),'exec')
    (b/'files.json').write_text(json.dumps(files))
    print('DELTA_PREFLIGHT_OK: %d changed source files'%len(files),flush=True)
def mysql_snapshot(src,live,b):
    spec=importlib.util.spec_from_file_location('backup_helper',src/'scripts/delta-full-backup.py')
    helper=importlib.util.module_from_spec(spec);spec.loader.exec_module(helper)
    args,env=helper.mysql_access()
    main=run(['php','-r','require $argv[1]; echo $dbName;',str(live/'baseInfo.php')],stdout=subprocess.PIPE).stdout.decode()
    if not re.fullmatch(r'[A-Za-z0-9_]{1,64}',main): raise RuntimeError('INVALID_MOTHER_DB')
    def query(sql):
        return run(args+['-NB','-e',sql],env=env,stdout=subprocess.PIPE).stdout.decode().splitlines()
    known=set(query('SHOW DATABASES'))
    if main not in known: raise RuntimeError('MOTHER_DB_MISSING')
    names={n for n in known if n==main or n.startswith(main+'_rb') or n==main+'_sms_bridge'}
    for row in query("SELECT COALESCE(db_name,''),status FROM "+main+".reseller_bots WHERE COALESCE(is_deleted,0)=0"):
        name,_,status=row.partition('\t')
        if not name or name not in known:
            if status=='1': raise RuntimeError('ACTIVE_RESELLER_DB_MISSING')
            continue
        if name==main or not re.fullmatch(r'[A-Za-z0-9_]{1,64}',name): raise RuntimeError('INVALID_RESELLER_DB')
        names.add(name)
    if not all(re.fullmatch(r'[A-Za-z0-9_]{1,64}',n) for n in names): raise RuntimeError('INVALID_DB_NAME')
    dump=shutil.which('mysqldump') or shutil.which('mariadb-dump')
    if not dump: raise RuntimeError('MYSQLDUMP_REQUIRED')
    sql=b/'databases.sql'
    with sql.open('wb') as f:
        run([dump,*args[1:],'--lock-all-tables','--quick','--no-tablespaces','--hex-blob','--routines','--events','--triggers','--default-character-set=utf8mb4','--databases',*sorted(names)],env=env,stdout=f)
    if sql.stat().st_size<100: raise RuntimeError('EMPTY_DATABASE_BACKUP')
    with sql.open('rb') as f:
        f.seek(max(0,sql.stat().st_size-8192))
        if b'-- Dump completed on ' not in f.read(): raise RuntimeError('INCOMPLETE_DATABASE_BACKUP')
    run(['gzip',str(sql)])
    run(['gzip','-t',str(sql)+'.gz'])
    print('DELTA_DATABASE_BACKUP_OK: %d databases'%len(names),flush=True)
def backup(src,live,b):
    if candidates(src,live)!=json.loads((b/'files.json').read_text()): raise RuntimeError('LIVE_FILES_CHANGED_AFTER_PREFLIGHT')
    mysql_snapshot(src,live,b)
    # Complete bot tree, with runtime data, stored in the root-only backup directory.
    run(['tar','-czf',str(b/'bot-files.tar.gz'),'--exclude=./.git','-C',str(live),'.'])
    run(['gzip','-t',str(b/'bot-files.tar.gz')])
    files=json.loads((b/'files.json').read_text())
    for rel in files:
        dst=safe_dest(live,rel)
        if dst.exists():
            to=b/'original'/rel;to.parent.mkdir(parents=True,exist_ok=True)
            shutil.copy2(dst,to);st=dst.stat();os.chown(to,st.st_uid,st.st_gid)
    print('DELTA_FILE_BACKUP_OK',flush=True)
def atomic_copy(source,dst,uid,gid,mode):
    missing=[];parent=dst.parent
    while not parent.exists():
        missing.append(parent);parent=parent.parent
    for folder in reversed(missing):
        folder.mkdir(mode=0o755);os.chmod(folder,0o755)
    fd,tmp=tempfile.mkstemp(prefix='.delta-update.',dir=dst.parent)
    os.close(fd)
    try:
        shutil.copyfile(source,tmp);os.chown(tmp,uid,gid);os.chmod(tmp,mode)
        os.replace(tmp,dst)
    finally:
        if os.path.exists(tmp): os.unlink(tmp)
def install(src,live,b):
    files=json.loads((b/'files.json').read_text())
    import grp
    gid=grp.getgrnam('www-data').gr_gid
    with (b/'applied.jsonl').open('a') as log:
        for rel in files:
            dst=safe_dest(live,rel);p=src/rel
            log.write(json.dumps(rel)+'\n');log.flush();os.fsync(log.fileno())
            atomic_copy(p,dst,0,gid,0o755 if p.stat().st_mode&0o111 else 0o644)
    print('DELTA_SOURCE_INSTALL_OK',flush=True)
def rollback(src,live,b):
    log=b/'applied.jsonl'
    if not log.exists(): return
    for rel in reversed([json.loads(x) for x in log.read_text().splitlines()]):
        dst=safe_dest(live,rel);p=b/'original'/rel
        if p.exists():
            st=p.stat();atomic_copy(p,dst,st.st_uid,st.st_gid,stat.S_IMODE(st.st_mode))
        elif dst.exists(): dst.unlink()
    print('DELTA_CODE_ROLLBACK_OK',flush=True)
if __name__=='__main__':
    if len(sys.argv)!=5 or sys.argv[1] not in ('preflight','backup','install','rollback','wait-workers','check-workers'): sys.exit(2)
    action=sys.argv[1];src,live,b=map(Path,sys.argv[2:])
    if os.geteuid()!=0 or not b.is_dir() or b.is_symlink(): sys.exit(2)
    try: globals()[action.replace('-','_')](src,live,b)
    except Exception as e:
        print('DELTA_UPDATE_RUNTIME_ERROR: '+str(e),file=sys.stderr);sys.exit(1)
