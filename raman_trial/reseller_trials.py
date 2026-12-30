"""Reseller trial allowances. All mutations run on the single trial worker."""
import json
import logging
import pathlib
import re
import secrets
import sqlite3
import subprocess
import time
from decimal import Decimal
if __package__:
    from . import raman_core as core
else:
    import raman_core as core

Invalid = core.Invalid
one = core.one
log = logging.getLogger("delta-reseller-trials")
MIB = 1024**2
GIB = 1024**3


def init(db):
    db.executescript("""
    CREATE TABLE IF NOT EXISTS trial_grants(
        rid INTEGER PRIMARY KEY, unit TEXT NOT NULL CHECK(unit IN ('count','volume')),
        amount INTEGER NOT NULL CHECK(amount>=0), revision INTEGER NOT NULL);
    CREATE TABLE IF NOT EXISTS trial_issues(
        id INTEGER PRIMARY KEY, rid INTEGER NOT NULL, uid INTEGER NOT NULL,
        plan INTEGER NOT NULL, server INTEGER NOT NULL, remark TEXT NOT NULL UNIQUE,
        payload TEXT NOT NULL, bytes INTEGER NOT NULL, created INTEGER NOT NULL,
        status TEXT NOT NULL CHECK(status IN ('pending','retry','done','failed')), link TEXT);
    CREATE INDEX IF NOT EXISTS trial_totals ON trial_issues(rid,status,bytes);
    CREATE INDEX IF NOT EXISTS trial_user ON trial_issues(rid,uid,plan,status);
    CREATE TABLE IF NOT EXISTS trial_updates(
        rid INTEGER NOT NULL, event INTEGER NOT NULL, created INTEGER NOT NULL,
        PRIMARY KEY(rid,event));
    """)
    # There is only one delivery worker. A pending row on startup was interrupted.
    with db:
        db.execute("UPDATE trial_issues SET status='retry' WHERE status='pending'")


def directory(rid=0, page=0, token=False):
    # Credentials remain on this host. PHP reads the existing mother config.
    base = pathlib.Path(__file__).resolve().parents[1] / "baseInfo.php"
    code = """
    ob_start(); require $argv[1]; ob_end_clean();
    mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
    $c=new mysqli('localhost',$dbUserName,$dbPassword,$dbName);
    $rid=(int)$argv[2];$offset=(int)$argv[3];$private=$rid>0 && $argv[4]==='1';
    $cols='id,bot_username'.($private?',bot_token':'');
    $where='is_deleted=0'.($rid>0?' AND id='.$rid:'');
    if($private)$where.=' AND status=1 AND (expires_at=0 OR expires_at>=UNIX_TIMESTAMP())';
    $rows=$c->query("SELECT $cols FROM reseller_bots WHERE $where ORDER BY id DESC LIMIT $offset,11");
    echo json_encode($rows->fetch_all(MYSQLI_ASSOC),JSON_THROW_ON_ERROR);
    """
    try:
        p = subprocess.run(["/usr/bin/php","-r",code,str(base),str(rid),str(page*10),str(int(token))],
                           capture_output=True,check=True,timeout=6)
        result = json.loads(p.stdout)
    except (OSError,ValueError,subprocess.SubprocessError):
        raise Invalid("دریافت اطلاعات نمایندگی ممکن نشد. دوباره تلاش کنید.") from None
    if not rid:
        return result
    if not result or int(result[0]["id"]) != rid:
        raise Invalid("ربات نمایندگی در دسترس نیست.")
    if token and not re.fullmatch(r"[0-9]+:[A-Za-z0-9_-]+",result[0].get("bot_token") or ""):
        raise Invalid("توکن نمایندگی معتبر نیست.")
    return result[0]


def bot_title(row):
    return "@"+str(row["bot_username"] or "بدون نام")+"  #"+str(row["id"])


def snapshot(db, rid):
    row = db.execute("SELECT unit,amount,revision FROM trial_grants WHERE rid=?",(rid,)).fetchone()
    unit,total,revision = row or ("count",0,0)
    done = held = 0
    for status,count,size in db.execute("""SELECT status,count(*),sum(bytes) FROM trial_issues
        WHERE rid=? AND status IN ('done','pending') GROUP BY status""",(rid,)):
        amount = count if unit=="count" else size
        if status=="done":
            done = amount
        else:
            held = amount
    return dict(unit=unit,total=total,used=done,held=held,left=max(0,total-done-held),revision=revision)


def units(unit,value):
    if unit=="count":
        return f"{value:,} تست"
    if value>=GIB and value%GIB==0:
        return f"{value//GIB:,} گیگابایت"
    return f"{value/MIB:,.3f}".rstrip("0").rstrip(".")+" مگابایت"


def summary(q):
    lines=[]
    for key,label in (("total","کل سهمیه"),("used","مصرف‌شده"),("held","در انتظار تحویل"),("left","باقی‌مانده قابل استفاده")):
        if key!="held" or q[key]:
            lines.append(label+": "+units(q["unit"],q[key]))
    return "\n".join(lines)


def parse_amount(unit,text):
    text=text.strip().lower().replace("٫",".").replace("٬","").replace(",","")
    if unit=="count":
        return core.number(text,0,10**8)
    match=re.fullmatch(r"(\d{1,8}(?:\.\d{1,6})?)\s*(gb|mb|مگ|مگابایت|گیگ|گیگابایت)?",text)
    if not match:
        raise Invalid("حجم را مثل 5 یا 500 MB وارد کنید.")
    factor=MIB if match[2] in ("mb","مگ","مگابایت") else GIB
    return round(Decimal(match[1])*factor)


def grant(db,rid,unit,amount,revision):
    with db:
        db.execute("BEGIN IMMEDIATE")
        current=snapshot(db,rid)
        if current["revision"]!=revision:
            raise Invalid("سهمیه تغییر کرده است. صفحه را دوباره باز کنید.")
        db.execute("INSERT OR REPLACE INTO trial_grants VALUES(?,?,?,?)",(rid,unit,amount,revision+1))


def admin_action(bot,uid,data):
    if data.startswith("a:tq:") and not bot.is_admin(uid):
        raise Invalid("دسترسی ندارید.")
    if not re.fullmatch(r"a:tq:(list|show|count|volume|add):[0-9]{1,10}",data):
        raise Invalid("گزینه معتبر نیست.")
    bot.wizard=None
    _,_,action,ref=data.split(":")
    num=int(ref)
    if action=="list":
        results=directory(page=num)
        rows=one([(bot_title(r),"a:tq:show:"+str(r["id"])) for r in results[:10]])
        nav=[]
        if num: nav.append(("قبلی",f"a:tq:list:{num-1}"))
        if len(results)>10: nav.append(("بعدی",f"a:tq:list:{num+1}"))
        if nav: rows.append(nav)
        return bot.send(uid,"🤖 نمایندگی را انتخاب کنید." if results else "نمایندگی ثبت نشده است.",
                        rows+one([("🔙 بازگشت","a:home")]))
    if not num: raise Invalid("شناسه نمایندگی معتبر نیست.")
    name=bot_title(directory(num))
    q=snapshot(bot.db,num)
    if action=="show":
        return bot.send(uid,"🎁 سهمیه تست "+name+"\n\n"+summary(q)+"\n\nتغییر سقف یا واحد، مصرف قبلی را پاک نمی‌کند. سقف صفر، صدور را می‌بندد.",
            one([("🔢 تعیین سقف تعداد",f"a:tq:count:{num}"),("📦 تعیین سقف حجم",f"a:tq:volume:{num}"),
                 ("➕ شارژ سهمیه فعلی",f"a:tq:add:{num}"),("🔄 بروزرسانی",data),("🔙 بازگشت","a:tq:list:0")]))
    unit=q["unit"] if action=="add" else action
    prompt="تعداد تست را وارد کنید." if unit=="count" else "حجم را به گیگابایت وارد کنید یا مثلاً 500 MB بنویسید. هر گیگابایت 1024 مگابایت است."
    bot.wizard={"step":"reseller_grant","rid":num,"unit":unit,"revision":q["revision"],"add":action=="add"}
    return bot.send(uid,name+"\n"+("افزایش سهمیه\n" if action=="add" else "تعیین سقف کل با احتساب مصرف قبلی\n")+prompt,
                    one([("🔙 لغو",f"a:tq:show:{num}")]))


def admin_amount(bot,uid,text):
    w=bot.wizard
    rid=w["rid"]
    directory(rid)
    amount=parse_amount(w["unit"],text)
    if w["add"]:
        amount+=snapshot(bot.db,rid)["total"]
    if amount>10**17: raise Invalid("عدد خارج از محدوده است.")
    grant(bot.db,rid,w["unit"],amount,w["revision"])
    bot.wizard=None
    return admin_action(bot,uid,f"a:tq:show:{rid}")


def active_plans(db):
    return db.execute("""SELECT p.* FROM plans p JOIN servers s ON s.id=p.server
        WHERE p.active=1 AND s.enabled=1 AND s.deleted=0 ORDER BY p.id""").fetchall()


def reserve(db,rid,uid,pid):
    with db:
        db.execute("BEGIN IMMEDIATE")
        q=snapshot(db,rid)
        if not q["total"]: raise Invalid("دریافت تست غیرفعال است.")
        plan=next((x for x in active_plans(db) if x["id"]==pid),None)
        if not plan: raise Invalid("این پلن تست در دسترس نیست.")
        pending=db.execute("""SELECT * FROM trial_issues WHERE rid=? AND uid=? AND plan=?
            AND status='pending'""",(rid,uid,pid)).fetchone()
        if pending: return pending
        used=db.execute("SELECT COUNT(*) FROM trial_issues WHERE rid=? AND uid=? AND plan=? AND status='done'",
                        (rid,uid,pid)).fetchone()[0]
        if plan["cap"]!=-1 and used>=plan["cap"]:
            raise Invalid("سهمیه شما برای این تست به پایان رسیده است.")
        retry=db.execute("""SELECT * FROM trial_issues WHERE rid=? AND uid=? AND plan=?
            AND status='retry' AND server=? ORDER BY id DESC LIMIT 1""",(rid,uid,pid,plan["server"])).fetchone()
        if retry and json.loads(retry["payload"])["expire"]<=time.time():
            db.execute("UPDATE trial_issues SET status='failed' WHERE id=?",(retry["id"],))
            retry=None
        size=retry["bytes"] if retry else core.panel_bytes(plan["bytes"])
        if q["left"] < (1 if q["unit"]=="count" else size):
            raise Invalid("ظرفیت این اشتراک تست به پایان رسیده است.")
        if retry:
            db.execute("UPDATE trial_issues SET status='pending' WHERE id=?",(retry["id"],))
            return retry
        for _ in range(100):
            name=str(10000+secrets.randbelow(90000))
            if not db.execute("SELECT 1 FROM claims WHERE remark=? UNION ALL SELECT 1 FROM trial_issues WHERE remark=?",
                              (name,name)).fetchone(): break
        else: raise Invalid("صدور تست فعلاً ممکن نیست.")
        now=int(time.time())
        payload={"username":name,"status":"active","expire":now+plan["days"]*86400,
                 "data_limit":size,"data_limit_reset_strategy":"no_reset","group_ids":json.loads(plan["groups"]),
                 "note":f"Trial {rid} {uid} "+secrets.token_hex(16)}
        cur=db.execute("""INSERT INTO trial_issues(rid,uid,plan,server,remark,payload,bytes,created,status)
            VALUES(?,?,?,?,?,?,?,?,'pending')""",(rid,uid,pid,plan["server"],name,json.dumps(payload),size,now))
        return db.execute("SELECT * FROM trial_issues WHERE id=?",(cur.lastrowid,)).fetchone()


def issue(bot,child,rid,uid,pid):
    try:
        return _deliver(bot,child,rid,uid,pid)
    except Exception:
        # Keep the original payload for retries without charging a failed delivery.
        bot.write("""UPDATE trial_issues SET status='retry'
            WHERE rid=? AND uid=? AND plan=? AND status='pending'""",(rid,uid,pid))
        raise


def _deliver(bot,child,rid,uid,pid):
    for attempt in range(5):
        row=reserve(bot.db,rid,uid,pid)
        link=row["link"]
        payload=json.loads(row["payload"])
        if payload["expire"]<=time.time():
            bot.write("UPDATE trial_issues SET status='failed' WHERE id=?",(row["id"],))
            continue
        if not link:
            server=bot.server_row(row["server"])
            try:
                link=core.Panel(server).provision(payload)
            except core.RemarkConflict:
                bot.write("UPDATE trial_issues SET status='failed' WHERE id=?",(row["id"],))
                continue
            except core.Fault as exc:
                if exc.status in (400,401,403,422):
                    bot.write("UPDATE trial_issues SET status='failed' WHERE id=?",(row["id"],))
                raise
            bot.write("UPDATE trial_issues SET link=? WHERE id=?",(link,row["id"]))
        # Reuse the same verified subscription on delivery retries.
        child.send_trial(uid,row,link)
        with bot.db:
            bot.db.execute("UPDATE trial_issues SET status='done' WHERE id=? AND status='pending'",(row["id"],))
        return
    raise Invalid("صدور تست ممکن نشد. دوباره تلاش کنید.")


def process(bot,event):
    rid,uid,eid=event["rid"],event["uid"],event["event_id"]
    row=directory(rid,token=True)
    # Dedicated client: never replace the mother's token, user state or admin identity.
    child=core.Bot({"admin_id":0,"bot_url":bot.cfg.get("bot_url",""),"token":row["bot_token"]},bot.db)
    child.ui.colors=event["colors"] if isinstance(event.get("colors"),dict) else {}
    if not bot.write("INSERT OR IGNORE INTO trial_updates VALUES(?,?,?)",(rid,eid,int(time.time()))).rowcount:
        return
    bot.write("DELETE FROM trial_updates WHERE created<?",(int(time.time())-7*86400,))
    try:
        if event["action"]=="plans":
            q=snapshot(bot.db,rid)
            if not q["total"]: raise Invalid("دریافت تست غیرفعال است.")
            choices=[]
            for plan in active_plans(bot.db):
                cost=1 if q["unit"]=="count" else core.panel_bytes(plan["bytes"])
                if cost>q["left"] and not bot.row("SELECT 1 FROM trial_issues WHERE rid=? AND uid=? AND plan=? AND status='pending'",(rid,uid,plan["id"])):
                    continue
                title=plan["title"]+" | "+core.size(plan["bytes"])+" | "+str(plan["days"])+" روز"
                choices.append((title,"rtc:claim:"+str(plan["id"])))
            text="🎁 پلن تست را انتخاب کنید." if choices else "فعلاً ظرفیت تست در دسترس نیست."
            markup=core.kb(one(choices+[("🔙 بازگشت","mainMenu")]))
            child.trial_colors(markup)
            try:
                return child.tg("editMessageText",chat_id=uid,message_id=event["mid"],text=text,reply_markup=markup)
            except core.Fault as exc:
                if exc.not_modified: return
                if exc.status!=400: raise
                return child.tg("sendMessage",chat_id=uid,text=text,reply_markup=markup)
        issue(bot,child,rid,uid,int(event["action"].split(":")[1]))
        return
    except Invalid as exc:
        text=str(exc) if str(exc).startswith(("این پلن تست","سهمیه شما","ظرفیت این","دریافت تست")) else "صدور تست ممکن نشد. دوباره همین پلن را انتخاب کنید."
    except Exception as exc:
        log.warning("Trial delivery rid=%d error=%s",rid,type(exc).__name__)
        text="تحویل تست کامل نشد. دوباره همین پلن را انتخاب کنید."
    child.notify(uid,text,one([("🔙 بازگشت","mainMenu")]))
