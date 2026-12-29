#!/usr/bin/env python3
"""Offline maintenance. Pause bot writes and cron jobs before applying."""
import argparse, fcntl, gzip, os, re, shutil, subprocess, tempfile
from pathlib import Path

def check(ok, msg):
    if not ok:
        raise SystemExit(msg)

def candidate(name):
    return re.fullmatch(r'delta_rb[1-9][0-9]*', name) is not None

def sql(statement):
    return subprocess.check_output([client, *auth, '-N', '-B',
                                    '-e', statement], text=True).splitlines()

def state():
    schemas = set(sql('SHOW DATABASES'))
    check(keep <= schemas, 'Missing protected databases: ' + str(keep - schemas))
    rows = sql("SELECT id,TRIM(db_name),status,is_deleted FROM delta.reseller_bots "
               "WHERE TRIM(db_name) REGEXP '^delta_rb[0-9]+$' ORDER BY id")
    links = {}
    for row in rows:
        rid, name, status, deleted = row.split('\t')
        check(candidate(name) and rid.isdecimal(), 'Unexpected mapping: '+row)
        check((name in keep) == ('delta_rb'+rid in keep), 'Protected ID mismatch: '+row)
        links.setdefault(name, []).append((rid,status,deleted))
    return {n:(n in schemas,links.get(n,[])) for n in schemas.union(links)
            if candidate(n) and n not in keep}

def backup(name):
    path = folder / (name+'.sql.gz')
    args = [dump,*auth,'--single-transaction','--quick',
            '--routines','--events','--triggers','--databases',name]
    with subprocess.Popen(args, stdout=subprocess.PIPE) as p, gzip.open(path,'wb',compresslevel=2) as out:
        shutil.copyfileobj(p.stdout,out)
        check(p.wait()==0, 'Dump failed: '+name)
    with gzip.open(path,'rb') as src:
        head = src.read(65536)
        check(('USE '+chr(96)+name+chr(96)+';').encode() in head, 'Invalid dump: '+name)
        while src.read(1048576):
            pass
    with path.open('rb') as f:
        os.fsync(f.fileno())

def run():
    plan = state()
    print('KEEP:', *sorted(keep))
    for n,(exists,refs) in sorted(plan.items()):
        active = any(s=='1' and d=='0' for _,s,d in refs)
        print(n, 'DROP' if exists else 'STALE LINK', 'ACTIVE' if active else '', 'links:',len(refs))
    print('Targets:',len(plan),'Physical:',sum(v[0] for v in plan.values()))
    if not plan or not args.apply:
        return
    check(os.geteuid()==0 and os.isatty(0),'Run as root interactively')
    print('Stop bot writes and cron first. Linked bots, including ACTIVE ones, will be disabled.')
    phrase = 'DELETE '+str(len(plan))
    check(input('Type '+phrase+' to back up and delete: ')==phrase,'Cancelled')
    global folder
    folder = Path(tempfile.mkdtemp(prefix='delta-clean-',dir='/root'))
    print('Private backups:',folder,flush=True)
    (folder/'plan.txt').write_text(repr(plan))
    for n in sorted(keep)+sorted(n for n,v in plan.items() if v[0]):
        print('Backup',n,flush=True)
        backup(n)
    check(state()==plan, 'Inventory changed. No deletions performed.')
    for n,(exists,refs) in sorted(plan.items()):
        check(candidate(n) and n not in keep, 'Protected')
        check(state().get(n)==(exists,refs), 'Changed: '+n)
        if exists:
            sql('DROP DATABASE '+chr(96)+n+chr(96))
        if refs:
            ids = ','.join(r[0] for r in refs)
            sql("UPDATE delta.reseller_bots SET status=0,is_deleted=1,deleted_at=UNIX_TIMESTAMP(),db_name='' "
                "WHERE id IN ("+ids+") AND BINARY TRIM(db_name)='"+n+"'")
        print('Cleaned',n,flush=True)
    check(not state(),'Some entries remain. Review the preview.')
    print('Verified. KEEP:',*sorted(keep))

if __name__=='__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--keep',nargs='+',required=True)
    parser.add_argument('--apply',action='store_true')
    login = parser.add_mutually_exclusive_group()
    login.add_argument('--ask-password',action='store_true')
    login.add_argument('--bot-config',action='store_true')
    args = parser.parse_args()
    check(all(candidate(n) for n in args.keep),'Use full reseller schema names')
    keep = {'delta',*args.keep}
    client = shutil.which('mariadb') or shutil.which('mysql')
    dump = shutil.which('mariadb-dump') or shutil.which('mysqldump')
    check(client and dump,'Install MySQL/MariaDB client and dump tools')
    os.umask(0o077)
    lock = open('/root/.delta-clean.lock','a')
    fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)

    import getpass, json
    try:
        with tempfile.TemporaryDirectory(prefix='delta-login-',dir='/run') as tmp:
            auth = ['--protocol=socket','-uroot']
            if args.bot_config or args.ask_password:
                user = 'root'
                if args.bot_config:
                    code = ('ob_start(); require "baseInfo.php"; ob_end_clean(); '
                            'echo json_encode([$dbUserName,$dbPassword,$dbName]);')
                    try:
                        raw = subprocess.check_output(['runuser','-u','www-data','--','php','-r',code],
                            cwd='/var/www/html/deltabotvps', stderr=subprocess.DEVNULL)
                        user,password,db = json.loads(raw)
                        check(db=='delta' and user and isinstance(user,str) and isinstance(password,str),
                              'Unexpected bot database configuration')
                    except (OSError,ValueError,subprocess.CalledProcessError):
                        raise SystemExit('Cannot read bot config as www-data. Try --ask-password.')
                else:
                    check(os.isatty(0),'Interactive terminal required')
                    password = getpass.getpass('MySQL root password: ')
                def quote(value):
                    check('\0' not in value, 'Invalid configuration')
                    return '"'+value.replace('\\','\\\\').replace('"','\\"').replace('\n','\\n').replace('\r','\\r')+'"'
                path = Path(tmp)/'login.cnf'
                with path.open('x') as out:
                    out.write('[client]\nuser='+quote(user)+'\npassword='+quote(password)+'\n')
                auth = ['--defaults-file='+str(path),'--protocol=socket','--user='+user]
            if args.apply:
                grants = sql('SHOW GRANTS')
                check(any(re.match(r'^GRANT (?:ALL PRIVILEGES|[A-Z ,]*\bSHOW DATABASES\b[A-Z ,]*) ON \*\.\* TO ',g) for g in grants),
                      'Full schema visibility required. Retry with --ask-password for MySQL root.')
            elif args.bot_config:
                print('Preview limited to databases visible to the bot account.')
            run()
    except subprocess.CalledProcessError:
        raise SystemExit('MySQL command failed. For login error 1045 use --ask-password or --bot-config.')
