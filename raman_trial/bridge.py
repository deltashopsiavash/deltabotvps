#!/usr/bin/env python3
"""Raman 1.1.9 adapter for Delta's authenticated mother-bot webhook.
Never polls Telegram, changes the webhook, or touches the paid-orders database.
"""
import json
import ipaddress
import hmac
import secrets
import logging
import os
import pathlib
import queue
import re
import socket
import socketserver
import sqlite3
import subprocess
import threading
import time

if __package__:
    from . import reseller_trials as trials
    from .raman_core import Bot, Fault, Invalid, open_db, one
else:
    import reseller_trials as trials
    from raman_core import Bot, Fault, Invalid, open_db, one

PREFIX = "rt:"
DATA = pathlib.Path(os.environ.get("RAMAN_DATA", "/var/lib/delta-raman-trial"))
SOCKET = pathlib.Path(os.environ.get("DELTA_RAMAN_SOCKET", "/run/delta-raman-trial/bridge.sock"))
MAX_REQUEST = 256 * 1024
log = logging.getLogger("delta-raman-trial")


def prefixed_markup(markup, prefix=PREFIX):
    """Namespace every Raman callback, including group-picker edits."""
    if not isinstance(markup, dict):
        return markup
    rows = []
    for row in markup.get("inline_keyboard", []):
        result = []
        for original in row:
            b = dict(original)
            if "callback_data" in b:
                cb = b["callback_data"]
                b["callback_data"] = {"delta:main": "mainMenu",
                                      "delta:settings": "botSettings"}.get(cb, prefix + cb)
                if len(b["callback_data"].encode()) > 64:
                    raise Invalid("دکمه نامعتبر است.")
            result.append(b)
        rows.append(result)
    return {**markup, "inline_keyboard": rows}


class EmbeddedBot(Bot):
    prefix = PREFIX
    def __init__(self, cfg, db, state_path):
        super().__init__(cfg, db)
        self.children = {}
        self.state_path = pathlib.Path(state_path)
        trials.init(self.db)
        self.write("CREATE TABLE IF NOT EXISTS delta_raman_updates(id INTEGER PRIMARY KEY, created INTEGER NOT NULL)")
        self.publish()

    def enabled(self):
        return self.get("embedded_enabled", "0") == "1"

    def publish(self):
        # No tokens, subscription URLs, panel credentials or wizard input.
        tmp = self.state_path.with_suffix(".tmp")
        with tmp.open("w", encoding="utf-8") as f:
            json.dump({"enabled": self.enabled(), "admins": [r["id"] for r in self.q("SELECT id FROM admins")]}, f)
        os.replace(tmp, self.state_path)

    def sync_owner(self, uid):
        if uid == self.owner:
            return
        old = self.owner
        self.owner = uid
        self.cfg["admin_id"] = uid
        if not self.is_admin(old):
            self.cancel(old)
            self.write("DELETE FROM outbox WHERE kind='report' AND uid=?", (old,))
        self.write("UPDATE users SET blocked=0 WHERE id=?", (uid,))
        self.publish()

    def toggle(self):
        self.put("embedded_enabled", "0" if self.enabled() else "1")
        self.publish()

    def tg(self, method, **kw):
        if method in ("getUpdates", "deleteWebhook", "setWebhook"):
            raise RuntimeError("Embedded bot must not manage the webhook")
        if "reply_markup" in kw:
            kw["reply_markup"] = prefixed_markup(kw["reply_markup"], self.prefix)
            self.trial_colors(kw["reply_markup"])
        return super().tg(method, **kw)

    def home(self, uid, page=0):
        self.wizard = None
        if not self.enabled():
            if self.is_admin(uid):
                return self.admin_home()
            return self.send(uid, "در حال حاضر اشتراک تست فعال نیست.",
                             one([("🔙 منوی اصلی", "delta:main")]))
        page = max(0, page)
        custom = self.q("SELECT * FROM buttons ORDER BY id LIMIT 20 OFFSET ?", (page*20,))
        total = self.row("SELECT count(*) n FROM buttons")["n"]
        rows = one([(self.get("trial_title","🎁 اشتراک تست"), "trial")] +
                   [(r["title"], "b:"+str(r["id"])) for r in custom])
        nav = []
        if page:
            nav.append(("◀️ قبلی", "h:"+str(page-1)))
        if (page+1)*20 < total:
            nav.append(("بعدی ▶️", "h:"+str(page+1)))
        if nav:
            rows.append(nav)
        if self.is_admin(uid):
            rows += one([("⚙️ مدیریت تست", "a:home")])
        rows += one([("🔙 منوی اصلی ربات", "delta:main")])
        return self.send(uid, self.get("welcome", "به بخش تست رایگان خوش آمدید 🌱\nگزینه مورد نظر را انتخاب کنید."), rows)

    def admin_home(self):
        self.wizard = None
        state = "🟢 روشن — غیرفعال کردن" if self.enabled() else "🔴 خاموش — فعال کردن"
        show_apps = self.show_install_buttons()
        back = "delta:settings" if self.admin == self.owner else "delta:main"
        return self.send(self.admin, "⚙️ تست پاسارگاد\nنمایش دکمه در منوی اصلی: "+("فعال ✅" if self.enabled() else "غیرفعال ❌")+
                         "\nدکمه‌های افزودن v2ray و V2Box: "+("روشن 🟢" if show_apps else "خاموش 🔴"),
                         one([(state, "a:toggle"),
                              ("🔴 خاموش افزودن" if show_apps else "🟢 روشن افزودن",
                               "a:install:0" if show_apps else "a:install:1"),
                              ("🎁 سهمیه تست نمایندگی‌ها", "a:tq:list:0"),
                              ("🖥 تنظیمات سرور", "a:servers"),
                              ("🔘 مدیریت دکمه‌ها", "a:buttons"),
                              ("👥 کاربران", "a:users:0"),
                              ("📢 پیام همگانی", "a:broadcast"),
                              ("📊 گزارش مدیر", "a:reports"),
                              ("💾 بکاپ", "a:backup"),
                              ("👮 ادمین", "a:admins"),
                              ("🔙 بازگشت", back)]))

    def buttons(self, page=0):
        # This is the welcome text of the trial section, not Delta's global /start.
        page = max(0, page)
        custom = self.q("SELECT * FROM buttons ORDER BY id LIMIT 20 OFFSET ?", (page*20,))
        total = self.row("SELECT count(*) n FROM buttons")["n"]
        rows = one([("✏️ تغییر متن ورود به بخش تست", "a:welcome"),
                    ("⚠️ تغییر متن اتمام سهمیه", "a:quota_text"),
                    ("✏️ تغییر نام دکمه اشتراک تست", "a:trialtitle"),
                    ("➕ افزودن دکمه", "a:addbutton")])
        for r in custom:
            bid=str(r["id"])
            rows.append([(r["title"],"a:buttonedit:"+bid+":title")])
            rows.append([("✏️ تغییر متن","a:buttonedit:"+bid+":body"),("🗑 حذف","a:delbutton:"+bid)])
        nav = []
        if page:
            nav.append(("◀️ قبلی", "a:buttons:"+str(page-1)))
        if (page+1)*20 < total:
            nav.append(("بعدی ▶️", "a:buttons:"+str(page+1)))
        if nav:
            rows.append(nav)
        return self.send(self.admin, "برای تغییر نام، روی عنوان دکمه بزنید. برای تغییر پیام آن، تغییر متن را انتخاب کنید.", rows+one([("🔙 بازگشت", "a:home")]))

    def callback(self, uid, data):
        self.actor = uid
        if data.startswith("a:"):
            if not self.is_admin(uid):
                raise Invalid("دسترسی به مدیریت تست مجاز نیست.")
            if data.startswith("a:tq:"):
                return trials.admin_action(self,uid,data)
            if data in ("a:install:0", "a:install:1"):
                self.put("show_install_buttons", data[-1])
                return self.admin_home()
            if data == "a:toggle":
                self.toggle()
                return self.admin_home()
        elif not self.enabled():
            # Stale Telegram keyboards must not bypass the off switch.
            if not self.answer_ui("دریافت اشتراک تست غیرفعال است.", True):
                self.send(uid, "دریافت اشتراک تست غیرفعال است.", one([("🔙 منوی اصلی", "delta:main")]))
            return
        return super().callback(uid, data)

    def message(self, uid, m):
        self.actor = uid
        if m.get("text", "").strip() == "/cancel" and self.is_admin(uid):
            return self.admin_home()
        if self.is_admin(uid) and self.wizard and self.wizard.get("step")=="reseller_grant":
            return trials.admin_amount(self,uid,m.get("text",""))
        if self.is_admin(uid) and not self.wizard:
            return self.admin_home()
        return super().message(uid, m)

    def restore_bytes(self, data):
        # A restore does not unexpectedly turn public issuance on/off.
        enabled = self.enabled()
        show_apps = self.show_install_buttons()
        super().restore_bytes(data)
        self.put("show_install_buttons", int(show_apps))
        self.put("embedded_enabled", int(enabled))
        trials.init(self.db)
        self.write("CREATE TABLE IF NOT EXISTS delta_raman_updates(id INTEGER PRIMARY KEY, created INTEGER NOT NULL)")
        self.publish()

    def cancel(self, uid):
        self.wizards.pop(uid, None)
        self.menu_messages.pop(uid, None)
        pending = self.pending_logins.pop(uid, None)
        if pending:
            pending[2].cancel()

    def process(self, event):
        if event["op"] == "cancel":
            target=self.children.get(event["rid"]) if event.get("rid") else self
            if target:
                target.cancel(event["uid"])
            return
        if event["op"]=="child_update":
            return handle_child(self,event)
        self.sync_owner(event["owner"])
        colors = event.get("colors")
        self.ui.colors = colors if isinstance(colors, dict) else {}
        update = event["update"]
        cb = update.get("callback_query")
        if cb:
            cb["data"] = cb["data"][len(self.prefix):]
        uid = (cb or update["message"])["from"]["id"]
        update_id = update["update_id"]
        # Telegram may retry an already accepted webhook. Do not issue twice
        # on a repeated delivery, including plans with more than one allowance.
        if self.row("SELECT 1 FROM delta_raman_updates WHERE id=?", (update_id,)):
            if cb:
                self.ack.submit(self.acknowledge, cb["id"])
            return
        # Public callbacks are checked before provisioning even when old
        # messages remain in Telegram. Module-only admins have no Delta roles.
        try:
            self.handle(update)
        except Exception as e:
            log.warning("Trial update failure: %s", type(e).__name__)
            try:
                if cb:
                    self.ack.submit(self.acknowledge, cb["id"])
                with self.menu_context(uid):
                    self.send(uid, "خطایی در بخش تست رخ داد؛ دوباره تلاش کنید.")
            except Exception:
                pass
        finally:
            self.write("INSERT OR IGNORE INTO delta_raman_updates VALUES(?,?)", (update_id, int(time.time())))
            self.write("DELETE FROM delta_raman_updates WHERE created<?", (int(time.time())-7*86400,))
            self.publish()



class ResellerBot(EmbeddedBot):
    """A private trial UI and catalog, with all grants kept on the mother."""
    prefix="rtc:"
    manager=0

    def __init__(self,parent,rid,row):
        self.parent,self.rid=parent,rid
        path=parent.state_path.parent/("child-"+str(rid))
        cfg={"admin_id":int(row["admin_userid"]),"token":row["bot_token"],
             "bot_url":parent.cfg.get("bot_url","")}
        super().__init__(cfg,open_db(str(path.with_suffix(".sqlite3"))),path.with_suffix(".json"))
        # Reuse the service's bounded executors, never its credentials or database.
        for pool in ("delivery","report_workers","panel_workers","ack"):
            setattr(self,pool,getattr(parent,pool))
        self.last_seen=time.monotonic()
        self.delegated=set()

    def enabled(self):
        return self.get("embedded_enabled","1")=="1"

    def is_admin(self,uid):
        return (uid>0 and uid==self.manager) or uid in getattr(self,'finishing',()) or super().is_admin(uid)

    def finish_logins(self):
        # A scoped manager has already authenticated when submitting credentials.
        self.finishing={uid for uid in self.pending_logins if uid in self.delegated}
        try:
            super().finish_logins()
        finally:
            self.finishing.clear()
            self.delegated.intersection_update(self.pending_logins)

    def local_plans(self):
        return self.get("own_catalog","0")=="1"

    def admin_home(self):
        self.wizard=None
        on=self.enabled()
        apps=self.show_install_buttons()
        q=trials.snapshot(self.parent.db,self.rid)
        body="🧪 تست پاسارگاد\nنمایش در منوی اصلی: "+("روشن ✅" if on else "خاموش ❌")
        body+="\nپلن‌ها: "+("اختصاصی نمایندگی" if self.local_plans() else "ربات مادر")
        body+="\n\n"+trials.summary(q)
        if not q["total"]:
            body+="\nبرای نمایش دکمه به کاربر، مدیر ربات مادر باید سهمیه تست بدهد."
        return self.send(self.admin,body,one([
            ("🟢 روشن — غیرفعال کردن" if on else "🔴 خاموش — فعال کردن","a:toggle"),
            ("🔴 خاموش افزودن" if apps else "🟢 روشن افزودن","a:install:0" if apps else "a:install:1"),
            ("🖥 تنظیمات سرور","a:servers"),
            ("🔘 مدیریت دکمه‌ها","a:buttons"),("👥 کاربران","a:users:0"),
            ("📢 پیام همگانی","a:broadcast"),("📊 گزارش مدیر","a:reports"),
            ("💾 بکاپ","a:backup"),("👮 ادمین","a:admins"),
            ("🔙 بازگشت","delta:settings" if self.admin in (self.owner,self.manager) else "delta:main")]))

    def servers(self):
        self.wizard=None
        local=self.local_plans()
        return self.send(self.admin,"🖥 تنظیمات سرور نمایندگی\nپلن فعال: "+
            ("اختصاصی" if local else "ربات مادر")+
            "\nبرای استفاده از سرور خودتان، سرور و پلن اضافه کنید و پلن اختصاصی را فعال کنید. هر دو حالت از سهمیه تست شما کم می‌کنند.",
            one([("استفاده از پلن‌های مادر" if local else "فعال کردن پلن اختصاصی","a:source:0" if local else "a:source:1"),
                 ("➕ افزودن سرور","a:addserver"),("➕ افزودن پلن","a:addplan"),
                 ("📋 پلن‌های اضافه‌شده","a:plans"),("🔄 ریست تمامی کاربران","a:resetall"),
                 ("🖥 سرورهای ثبت‌شده","a:serverlist"),("🔙 بازگشت","a:home")]))

    def login_panel(self,s):
        from urllib.parse import urlsplit
        addr=ipaddress.ip_address(urlsplit(s["base"]).hostname)
        if not addr.is_global or addr.is_multicast:
            raise Invalid("برای پنل نمایندگی آی‌پی عمومی وارد کنید.")
        return super().login_panel(s)

    def callback(self,uid,data):
        self.actor=uid
        if data.startswith("a:"):
            if not self.is_admin(uid) or data.startswith("a:tq"):
                raise Invalid("دسترسی ندارید.")
            if data in ("a:source:0","a:source:1"):
                if data.endswith(":1") and not trials.active_plans(self.db):
                    raise Invalid("ابتدا یک سرور و پلن فعال اضافه کنید.")
                self.put("own_catalog",data[-1])
                return self.servers()
        elif not trials.snapshot(self.parent.db,self.rid)["total"]:
            raise Invalid("دریافت تست غیرفعال است.")
        return super().callback(uid,"trial" if data=="plans" else data)

    def trial(self,uid):
        q=trials.snapshot(self.parent.db,self.rid)
        local=self.local_plans()
        choices=[]
        for plan in trials.active_plans(self.db if local else self.parent.db):
            cost=1 if q["unit"]=="count" else trials.core.panel_bytes(plan["bytes"])
            if cost<=q["left"]:
                title=plan["title"]+" | "+trials.core.size(plan["bytes"])+" | "+str(plan["days"])+" روز"
                choices.append((title,"claim:"+str(-plan["id"] if local else plan["id"])))
        return self.send(uid,"🎁 پلن تست را انتخاب کنید." if choices else "فعلاً ظرفیت تست در دسترس نیست.",
                         one(choices+[("🔙 بازگشت","home")]))

    def claim(self,uid,pid,retries=0):
        self.answer_ui()
        try:
            trials.issue(self.parent,self,self.rid,uid,pid)
        except Invalid as exc:
            if str(exc).startswith("سهمیه شما"):
                return self.quota_warning(uid)
            if str(exc).startswith(("این پلن تست","ظرفیت این","دریافت تست","پلن تغییر")):
                raise
            raise Invalid("صدور تست ممکن نشد. دوباره تلاش کنید.") from None
        except Exception as exc:
            log.warning("Trial delivery rid=%d error=%s",self.rid,type(exc).__name__)
            raise Invalid("تحویل تست کامل نشد. دوباره همین پلن را انتخاب کنید.") from None
        with self.db:
            self.report("🎁 اشتراک تست تحویل شد\nآیدی عددی: "+str(uid)+"\n"+trials.summary(trials.snapshot(self.parent.db,self.rid)))

    def user_usage(self,uid,epoch):
        return self.parent.row("SELECT count(*) n FROM trial_issues WHERE rid=? AND uid=? AND epoch=? AND status='done'",
                               (self.rid,uid,epoch))["n"]

    def backup_tag(self,data):
        # A reseller knows its Telegram token. Only accept snapshots made by this service.
        path=self.state_path.with_suffix(".key")
        if not path.exists():
            with path.open("xb") as f:
                f.write(secrets.token_bytes(32))
        return hmac.digest(path.read_bytes(),data,"sha256")

    def backup_bytes(self):
        data=super().backup_bytes()
        return data+self.backup_tag(data)

    def restore_bytes(self,data):
        if len(data)<33 or not hmac.compare_digest(self.backup_tag(data[:-32]),data[-32:]):
            raise Invalid("بکاپ متعلق به این نمایندگی نیست.")
        return super().restore_bytes(data[:-32])


def load_child(parent,rid):
    row=trials.directory(rid,token=True)
    owner=int(row["admin_userid"])
    if owner<=0 or row["bot_token"]==parent.cfg["token"]:
        raise Invalid("اطلاعات نمایندگی معتبر نیست.")
    child=parent.children.get(rid)
    if child and child.cfg["token"]!=row["bot_token"]:
        child.db.close()
        del parent.children[rid]
        child=None
    if not child:
        child=parent.children[rid]=ResellerBot(parent,rid,row)
    child.last_seen=time.monotonic()
    child.sync_owner(owner)
    return child


def handle_child(parent,event):
    child=load_child(parent,event["rid"])
    owner=child.owner
    update=event["update"]
    uid=(update.get("callback_query") or update["message"])["from"]["id"]
    child.manager=uid if event["manager"] else 0
    try:
        if not child.is_admin(uid):
            child.cancel(uid)
            if "message" in update:
                return
        child.process(dict(event,op="update",owner=owner))
        if child.manager and uid in child.pending_logins:
            child.delegated.add(uid)
        else:
            child.delegated.discard(uid)
    finally:
        child.manager=0

def resume_children(parent):
    # Resume scheduled jobs after a restart without opening every reseller permanently.
    now=int(time.time())
    for path in parent.state_path.parent.glob("child-*.sqlite3"):
        match=re.fullmatch(r"child-([1-9][0-9]*)",path.stem)
        if not match or path.is_symlink():
            continue
        rid=int(match[1])
        if rid in parent.children:
            continue
        try:
            db=sqlite3.connect(path.resolve().as_uri()+"?mode=ro",uri=True,timeout=0.2)
            try:
                opts=dict(db.execute("SELECT k,v FROM kv WHERE k LIKE 'backup_%'"))
                period=int(opts.get("backup_minutes",0))*60
                due=period and now>=max(int(opts.get("backup_last",0))+period,int(opts.get("backup_retry",0)))
                queued=db.execute("SELECT 1 FROM outbox WHERE next<=? LIMIT 1",(now,)).fetchone()
            finally:
                db.close()
            if due or queued:
                load_child(parent,rid)
        except Exception as exc:
            log.warning("Trial job unavailable rid=%d: %s",rid,type(exc).__name__)


def validate(event):
    if not isinstance(event, dict):
        return False
    if event.get("op") in ("child_summary","child_update"):
        if type(event.get("rid")) is not int or not 0<event["rid"]<=2147483647:
            return False
        if event["op"]=="child_summary":
            return True
        if type(event.get("manager")) is not bool:
            return False
    elif event.get("op") == "cancel":
        return (type(event.get("uid")) is int and event["uid"]>0
                and type(event.get("rid",0)) is int and 0<=event.get("rid",0)<=2147483647)
    elif event.get("op") != "update" or type(event.get("owner")) is not int or event["owner"] <= 0:
        return False
    prefix="rtc:" if event["op"]=="child_update" else PREFIX
    update = event.get("update")
    if not isinstance(update, dict) or type(update.get("update_id")) is not int:
        return False
    cb = update.get("callback_query")
    m = cb.get("message") if isinstance(cb, dict) else update.get("message")
    u = cb.get("from") if isinstance(cb, dict) else m.get("from") if isinstance(m, dict) else None
    if not isinstance(m, dict) or not isinstance(u, dict):
        return False
    chat = m.get("chat")
    if not isinstance(chat, dict) or chat.get("type") != "private" or type(u.get("id")) is not int or u["id"] <= 0 or chat.get("id") != u["id"]:
        return False
    if cb is not None:
        data = cb.get("data")
        return (isinstance(cb.get("id"), str) and isinstance(data, str)
                and data.startswith(prefix) and len(prefix) < len(data.encode()) <= 64)
    return isinstance(update.get("message"), dict)


class Receiver(socketserver.StreamRequestHandler):
    def handle(self):
        self.connection.settimeout(2)
        try:
            raw = self.rfile.readline(MAX_REQUEST+1)
            if len(raw) > MAX_REQUEST or not raw.endswith(b"\n"):
                raise ValueError()
            event = json.loads(raw)
            if not validate(event):
                raise ValueError()
            if event["op"]=="child_summary":
                db=sqlite3.connect((DATA/"bot.sqlite3").resolve().as_uri()+"?mode=ro",uri=True,timeout=0.4)
                try:
                    db.execute("BEGIN")
                    q=trials.snapshot(db,event["rid"])
                    result={"ok":True,"visible":q["total"]>0,"summary":trials.summary(q)}
                    self.wfile.write((json.dumps(result,ensure_ascii=False)+"\n").encode())
                finally:
                    db.close()
                return
            self.server.events.put_nowait(event)
            self.wfile.write(b'{"ok":true}\n')
        except (ValueError, TypeError, AttributeError, queue.Full, OSError, sqlite3.Error):
            try:
                self.wfile.write(b'{"ok":false}\n')
            except OSError:
                pass


class Bridge(socketserver.UnixStreamServer):
    request_queue_size = 64
    def __init__(self, path, events):
        self.events = events
        super().__init__(str(path), Receiver)


def load_config():
    # baseInfo.php is the existing mother installation config; never send the
    # token over argv or the Unix socket, never read a reseller configuration.
    base = pathlib.Path(__file__).resolve().parents[1] / "baseInfo.php"
    code = """
    ob_start(); require $argv[1]; ob_end_clean();
    mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
    $c = new mysqli('localhost',$dbUserName,$dbPassword,$dbName);
    $row = $c->query("SELECT value FROM setting WHERE type='MAIN_ADMIN_USERID' LIMIT 1")->fetch_assoc();
    $c->close();
    $primary=trim((string)($row['value']??''));
    if(ctype_digit($primary) && (int)$primary>0) $admin=(int)$primary;
    echo json_encode(['token'=>(string)$botToken,'admin_id'=>(int)$admin,'bot_url'=>trim((string)($botUrl??''))]);
    """
    p = subprocess.run(["/usr/bin/php", "-r", code, str(base)],
                       stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, timeout=10, check=True)
    cfg = json.loads(p.stdout)
    if not re.fullmatch(r"[0-9]+:[A-Za-z0-9_-]+", cfg.get("token", "")) or type(cfg.get("admin_id")) is not int or cfg["admin_id"] <= 0:
        raise RuntimeError("Invalid mother config")
    return cfg


def main():
    os.umask(0o077)
    DATA.mkdir(mode=0o700, parents=True, exist_ok=True)
    bot = EmbeddedBot(load_config(), open_db(str(DATA / "bot.sqlite3")), DATA / "view.json")
    events = queue.Queue(maxsize=256)
    if SOCKET.exists():
        # systemd runs only one instance; avoid replacing arbitrary files.
        import stat
        if not stat.S_ISSOCK(SOCKET.lstat().st_mode):
            raise RuntimeError("Unexpected socket path")
        SOCKET.unlink()
    with Bridge(SOCKET, events) as server:
        os.chmod(SOCKET, 0o600)
        threading.Thread(target=server.serve_forever, daemon=True).start()
        log.info("Mother webhook trial bridge ready")
        next_identity_check = next_child_check = 0
        while True:
            try:
                try:
                    event = events.get(timeout=0.25)
                except queue.Empty:
                    event = None
                if event is not None:
                    bot.process(event)
                if time.monotonic() >= next_identity_check:
                    cfg = load_config()
                    if cfg["token"] != bot.cfg["token"]:
                        # Restart with the new mother token, not a second poller.
                        raise SystemExit(1)
                    bot.sync_owner(cfg["admin_id"])
                    next_identity_check = time.monotonic()+15
                if time.monotonic() >= next_child_check:
                    resume_children(bot)
                    next_child_check=time.monotonic()+60
                for rid,child in list(bot.children.items()):
                    try:
                        if time.monotonic()-child.last_seen>300 and not child.inflight and not child.pending_logins:
                            child.db.close()
                            del bot.children[rid]
                            continue
                        child.finish_logins()
                        child.drain()
                        child.auto_backup()
                    except Exception as exc:
                        log.warning("Child trial maintenance rid=%d: %s",rid,type(exc).__name__)
                bot.finish_logins()
                bot.drain()
                bot.auto_backup()
            except Exception as e:
                log.warning("Trial worker failure: %s", type(e).__name__)
                time.sleep(1)


if __name__ == "__main__":
    main()
