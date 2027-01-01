#!/usr/bin/env python3
"""Independent Persian trial subscription bot for PasarGuard."""
import os, sys, json, sqlite3, time, re, secrets, ipaddress, logging, tempfile, hashlib, base64
from cryptography.fernet import Fernet, InvalidToken
import requests, threading, ssl, socket, io, html
import qrcode
from http import client as http_client
from concurrent.futures import ThreadPoolExecutor
from contextlib import contextmanager
import unicodedata
from decimal import Decimal, InvalidOperation
from datetime import datetime, timezone, timedelta
from urllib.request import Request, build_opener, HTTPRedirectHandler
from urllib.parse import urlencode, urlsplit, urlunsplit
from urllib.error import HTTPError, URLError

VERSION = "1.1.9"
DEFAULT_QUOTA_WARNING = "سهمیه شما به اتمام رسیده و شما قادر به دریافت تست نمیباشید"
BACKUP_LIMIT = 19 * 1024 * 1024
BACKUP_MAGIC = b"RAMAN-BACKUP-1\n"
ROOT = os.environ.get("RAMAN_DATA", "/var/lib/ramantest")
CONFIG = os.environ.get("RAMAN_CONFIG", "/etc/ramantest/config.json")
logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(message)s")
log = logging.getLogger("ramantest")
class Fault(Exception):
    def __init__(self, status=0, detail="",not_modified=False):
        self.status = status
        self.not_modified=not_modified
        super().__init__(detail or ("HTTP " + str(status) if status else "connection failure"))
class Invalid(Exception): pass
class RemarkConflict(Exception): pass
class PinRequired(Exception):
    def __init__(self,pin): self.pin=pin
class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs): return None
opener = build_opener(NoRedirect())
_connections=threading.local()
def tls_probe(base):
    u=urlsplit(base)
    host,port=u.hostname,u.port or 443
    def connect(context):
        with socket.create_connection((host,port),timeout=4) as raw:
            with context.wrap_socket(raw,server_hostname=host) as tls:
                return hashlib.sha256(tls.getpeercert(binary_form=True)).hexdigest()
    try:
        connect(ssl.create_default_context())
        return base,None
    except ssl.SSLCertVerificationError:
        # Discovery never sends credentials; require an independently verified pin.
        context=ssl.SSLContext(ssl.PROTOCOL_TLS_CLIENT)
        context.check_hostname=False
        context.verify_mode=ssl.CERT_NONE
        try: return base,connect(context)
        except OSError: raise Fault(0,"گواهی TLS پنل دریافت نشد.") from None
    except (OSError,ssl.SSLError):
        # Only fall back after an unauthenticated HTTP response from the API.
        plain=urlunsplit(("http",u.netloc,"","",""))
        for path in ("/api/admin/token","/dashboard/api/admin/token"):
            try: http(plain+path)
            except Fault as e:
                if e.status in (401,403,405): return plain,None
                if e.status in (404,502): continue
                raise
            else: return plain,None
        raise Fault(0,"ارتباط HTTP یا HTTPS با API پنل تأیید نشد.")

def pinned_http(url,method,data,form,headers,pin):
    u=urlsplit(url)
    if u.scheme!="https" or not re.fullmatch(r"[a-f0-9]{64}",pin):
        raise Fault(0,"تنظیم گواهی پنل نامعتبر است.")
    ctx=ssl.SSLContext(ssl.PROTOCOL_TLS_CLIENT)
    ctx.check_hostname=False
    ctx.verify_mode=ssl.CERT_NONE
    conn=http_client.HTTPSConnection(u.hostname,u.port or 443,timeout=4,context=ctx)
    try:
        conn.connect()
        actual=hashlib.sha256(conn.sock.getpeercert(binary_form=True)).hexdigest()
        if not secrets.compare_digest(actual,pin):
            raise Fault(0,"اثر انگشت گواهی پنل تغییر کرده است؛ قبل از ارسال رمز، گواهی جدید را بررسی و سرور را مجدداً ثبت کنید.")
        conn.sock.settimeout(7)
        h={"Accept":"application/json",**(headers or {})}
        body=None
        if data is not None:
            h["Content-Type"]="application/x-www-form-urlencoded" if form else "application/json"
            body=(urlencode(data) if form else json.dumps(data)).encode()
        conn.request(method,urlunsplit(("","",u.path or "/",u.query,"")),body=body,headers=h)
        response=conn.getresponse()
        if not 200<=response.status<300: raise Fault(response.status,"پنل "+u.netloc+" HTTP "+str(response.status))
        raw=response.read(8*1024*1024)
        try: return json.loads(raw) if raw else {}
        except ValueError: raise Fault(502,"پاسخ JSON پنل معتبر نیست.") from None
    except (OSError,http_client.HTTPException):
        raise Fault(0,"ارتباط HTTPS با پنل "+u.netloc+" برقرار نشد.") from None
    finally: conn.close()

def http(url, method="GET", data=None, form=False, headers=None, timeout=15,pin=None):
    if pin: return pinned_http(url,method,data,form,headers,pin)
    # Reuse TCP/TLS for Telegram; panel IP traffic must not use a system proxy.
    telegram=urlsplit(url).hostname=="api.telegram.org"
    if not hasattr(_connections,"sessions"): _connections.sessions={}
    session=_connections.sessions.get(telegram)
    if session is None:
        session=requests.Session()
        session.trust_env=telegram
        _connections.sessions[telegram]=session
    label="تلگرام" if telegram else "پنل "+str(urlsplit(url).netloc)
    path=urlsplit(url).path if not telegram else urlsplit(url).path.rsplit("/",1)[-1]
    started=time.monotonic()
    try:
        with session.request(method,url,data=data if form else None,json=data if not form else None,
                             headers={"Accept":"application/json",**(headers or {})},
                             timeout=(4,timeout) if telegram else (4,7),allow_redirects=False) as response:
            if 300<=response.status_code<400:
                raise Fault(response.status_code,label+" مسیر HTTP را تغییر می‌دهد؛ آدرس یا تنظیمات SSL پنل را بررسی کنید.")
            if response.status_code>=400:
                unchanged=False
                if telegram and response.status_code==400:
                    try: unchanged="message is not modified" in str(response.json().get("description","")).lower()
                    except ValueError: pass
                raise Fault(response.status_code,label+" HTTP "+str(response.status_code),not_modified=unchanged)
            try: return response.json() if response.content else {}
            except ValueError: raise Fault(502,label+" پاسخ JSON معتبر نداد.") from None
    except requests.exceptions.SSLError: raise Fault(0,label+" خطای TLS/SSL") from None
    except requests.exceptions.ConnectTimeout: raise Fault(0,label+" زمان اتصال تمام شد؛ IP، پورت، فایروال و مسیر شبکه بررسی شود.") from None
    except requests.exceptions.ReadTimeout: raise Fault(0,label+" در مهلت مقرر پاسخ نداد.") from None
    except requests.exceptions.ConnectionError as e:
        # Never log the exception string: Telegram URL contains the bot token.
        reason=str(e).lower()
        if "refused" in reason: message="اتصال رد شد؛ سرویس روی این IP و پورت گوش نمی‌دهد."
        elif "no route" in reason or "unreachable" in reason: message="مسیر شبکه در دسترس نیست."
        elif "reset" in reason or "remote end closed" in reason: message="اتصال از سمت سرور بسته شد؛ پروتکل HTTP و پورت را بررسی کنید."
        elif "name resolution" in reason or "getaddrinfo" in reason: message="خطای DNS."
        else: message="اتصال برقرار نشد؛ IP، پورت و مسیر شبکه را بررسی کنید."
        raise Fault(0,label+" "+message) from None
    except requests.exceptions.RequestException: raise Fault(0,label+" خطای درخواست شبکه") from None
    finally:
        elapsed=time.monotonic()-started
        if elapsed>2 and path!="getUpdates": log.info("Slow network: %s %s %.2fs",label,path.split("/")[1] if not telegram and "/" in path else path,elapsed)

def ip_base(value):
    m = re.fullmatch(r"([0-9.]+):([0-9]{1,5})", value.strip())
    if not m: raise Invalid("فقط IP و پورت مانند 10.121.21.34:8000، بدون /dashboard")
    try: ip = ipaddress.IPv4Address(m[1])
    except ValueError: raise Invalid("آدرس IP معتبر نیست.")
    port = int(m[2])
    if not 1 <= port <= 65535: raise Invalid("پورت معتبر نیست.")
    return "http://%s:%s" % (ip, port)

def domain(value):
    s=value.strip().lower()
    host,sep,port=s.partition(":")
    if sep and (not re.fullmatch(r"[0-9]{1,5}",port) or not 1<=int(port)<=65535):
        raise Invalid("پورت دامنه ساب معتبر نیست.")
    try: host=host.rstrip(".").encode("idna").decode("ascii")
    except UnicodeError: raise Invalid("دامنه معتبر نیست.")
    if len(host)>253 or not re.fullmatch(r"(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?",host):
        raise Invalid("دامنه ساب را بدون https:// و مسیر وارد کنید؛ پورت اختیاری است.")
    return host+(":"+port if sep else "")

def volume(value):
    try:
        value=str(value).strip().lower().replace("٫",".")
        mb=re.fullmatch(r"([\d.]+)\s*(?:mb|مگابایت|مگ)",value)
        if mb and Decimal(mb[1])>=1000:
            raise Invalid("برای حجم ۱۰۰۰ مگابایت به بالا، مقدار را به گیگابایت وارد کنید.")
        n = Decimal(mb[1])/1000 if mb else Decimal(value)
        if not n.is_finite() or n <= 0 or n > 10000: raise ValueError()
        b = n * 1000000000
        if b != b.to_integral_value(): raise ValueError()
        return int(b)
    except (InvalidOperation, ValueError): raise Invalid("حجم معتبر وارد کنید؛ مثلاً 0.1 برای 100 مگابایت.")

def number(value, low=1, high=1000000):
    try: n=int(value)
    except ValueError: raise Invalid("عدد صحیح وارد کنید.")
    if not low<=n<=high: raise Invalid("عدد خارج از محدوده است.")
    return n

def size(b):
    return str(b//1000000)+" مگابایت" if b<1000000000 and b%1000000==0 else format(Decimal(b)/1000000000,"f")+" گیگابایت"

def sub_link(raw, host):
    if not isinstance(raw,str) or not raw or any(x.isspace() or ord(x)<32 for x in raw):
        raise Invalid("پنل لینک اشتراک معتبر برنگرداند.")
    try:
        u=urlsplit(raw)
        if u.scheme:
            if u.scheme not in ("http","https") or not u.hostname or u.username or u.password or not u.path or u.path=="/":
                raise ValueError()
            u.port
            return raw
        if u.netloc or not u.path or u.path=="/": raise ValueError()
        # Only relative URLs need the configured subscription authority.
        return "https://"+host+"/"+raw.lstrip("/")
    except ValueError: raise Invalid("فرمت لینک پنل نامعتبر است.") from None

def qr_png(link):
    code=qrcode.QRCode(error_correction=qrcode.constants.ERROR_CORRECT_M,box_size=10,border=4)
    code.add_data(link)
    code.make(fit=True)
    stream=io.BytesIO()
    code.make_image(fill_color="black",back_color="white").save(stream,format="PNG")
    return stream.getvalue()

def panel_bytes(nominal):
    # Plans use decimal input units, including legacy backups. Claims store actual bytes.
    if nominal < 10**9:
        return max(1, round(Decimal(nominal) * 2**20 / 10**6))
    return round(Decimal(nominal) * 2**30 / 10**9)

def panel_size(n):
    unit, label = (2**20, " مگابایت") if n < 2**30 else (2**30, " گیگابایت")
    return f"{n/unit:.2f}".rstrip("0").rstrip(".") + label

def iran_time(timestamp):
    from zoneinfo import ZoneInfo
    local = datetime.fromtimestamp(timestamp, ZoneInfo("Asia/Tehran"))
    # Gregorian days since 1600-01-01 to the Solar Hijri 33-year cycle.
    days = (local.date() - datetime(1600,1,1).date()).days - 79
    cycles, days = divmod(days,12053)
    blocks, days = divmod(days,1461)
    year = 979 + cycles*33 + blocks*4
    if days >= 366:
        years, days = divmod(days-1,365)
        year += years
    if days < 186:
        month, day = divmod(days,31)
    else:
        month, day = divmod(days-186,30)
        month += 6
    return f"{year:04}/{month+1:02}/{day+1:02}، {local:%H:%M}".translate(str.maketrans("0123456789","۰۱۲۳۴۵۶۷۸۹"))

# Store only custom emoji spans, never an admin-provided parse mode or HTML.
EMOJI = re.compile(r"\ue000([0-9]{1,22}):([^\ue000\ue001]+)\ue001")
def marked_text(message):
    raw=message.get("text","")
    buf=raw.encode("utf-16-le")
    for e in sorted((e for e in message.get("entities",[]) if e.get("type")=="custom_emoji"),
                    key=lambda e:e["offset"],reverse=True):
        ident=str(e.get("custom_emoji_id",""))
        start=e["offset"]*2
        end=start+e["length"]*2
        if not re.fullmatch("[0-9]{1,22}",ident) or not 0<=start<end<=len(buf): continue
        buf=buf[:start]+("\ue000"+ident+":").encode("utf-16-le")+buf[start:end]+"\ue001".encode("utf-16-le")+buf[end:]
    return buf.decode("utf-16-le").strip()

def rich_text(text):
    parts=[]; entities=[]; offset=pos=0
    for m in EMOJI.finditer(text):
        before=text[pos:m.start()]
        offset+=len(before.encode("utf-16-le"))//2
        length=len(m[2].encode("utf-16-le"))//2
        parts.extend([before,m[2]])
        entities.append(dict(type="custom_emoji",offset=offset,length=length,custom_emoji_id=m[1]))
        offset+=length
        pos=m.end()
    return "".join(parts)+text[pos:],entities

def menu_button(title,action):
    m=EMOJI.search(title)
    if not m: return {"text":button_label(title,action),"callback_data":action}
    label=rich_text(title[:m.start()]+title[m.end():])[0].strip()
    return {"text":label or m[2],"icon_custom_emoji_id":m[1],"callback_data":action}

def copy_markup(link,base=""):
    rows=[]
    if len(link)<=256: rows.append([{"text":"📋 کپی لینک اشتراک","copy_text":{"text":link}}])
    if base.startswith("https://") and link.startswith(("https://","http://")):
        token=base64.urlsafe_b64encode(link.encode()).decode().rstrip("=")
        page=base.rstrip("/")+"/trial-install.html#"
        if len(page.encode())+len(token)+4<=2048:
            rows.append([{"text":"افزودن v2ray","url":page+"ng:"+token},
                         {"text":"افزودن V2Box","url":page+"box:"+token}])
    return {"inline_keyboard":rows} if rows else None

class Panel:
    def __init__(self, row):
        self.s = dict(row); self.token=None
        self.base=self.s.get("api") or self.s["base"]
        self.pin=self.s.get("tls_pin") or None
    def login(self, discover=False):
        candidates=[self.base]
        if discover: candidates=list(dict.fromkeys([self.s["base"],self.s["base"]+"/dashboard"]))
        for base in candidates:
            try:
                r=http(base+"/api/admin/token","POST",{"username":self.s["login"],"password":self.s["password"]},True,pin=self.pin)
                if not isinstance(r,dict) or not r.get("access_token"): raise Fault(502)
                self.token=r["access_token"]; self.base=base; return
            except Fault as e:
                if discover and e.status in (404,405,502): continue
                raise
        raise Fault(404,"مسیر API ورود پنل پیدا نشد؛ IP، پورت و نسخه پنل را بررسی کنید.")
    def call(self,path,method="GET",data=None):
        if not self.token: self.login()
        try: return http(self.base+path,method,data,headers={"Authorization":"Bearer "+self.token},pin=self.pin)
        except Fault as e:
            if e.status!=401: raise
            self.login()
            return http(self.base+path,method,data,headers={"Authorization":"Bearer "+self.token},pin=self.pin)
    def group_list(self,simple=False):
        out=[]; offset=0
        path="/api/groups/simple" if simple else "/api/groups"
        while True:
            r=self.call(path+"?"+urlencode({"offset":offset,"limit":100}))
            items=r.get("groups",[]) if isinstance(r,dict) else r
            if not isinstance(items,list): raise Fault(502)
            for g in items:
                if not isinstance(g,dict) or not isinstance(g.get("id"),int) or not g.get("name"): continue
                if g.get("is_disabled") or ("inbound_tags" in g and not g["inbound_tags"]): continue
                out.append(g)
            offset+=len(items)
            if not items or offset>= (r.get("total",offset) if isinstance(r,dict) else offset) or len(items)<100: break
            if offset>10000: raise Invalid("تعداد گروه‌ها بیش از محدوده است.")
        return out
    def groups(self):
        try: return self.group_list()
        except Fault as e:
            if e.status not in (403,404,405): raise
        # The lightweight endpoint has its own permission and applies the same
        # allowed-group scope. Never invent or bypass restricted group IDs.
        try:
            groups=self.group_list(simple=True)
            return [{**g,"simple":True} for g in groups]
        except Fault as e:
            if e.status==403:
                raise Invalid("پنل اجازه مشاهده گروه‌ها را نمی‌دهد (403). در نقش ادمین پنل دسترسی groups.read یا groups.read_simple و گروه‌های مجاز را فعال کنید. برای صدور تست users.create و users.read نیز لازم است؛ سپس دوباره تلاش کنید.")
            if e.status in (404,405):
                raise Invalid("مسیر لیست گروه‌ها در این نسخه پنل در دسترس نیست یا دسترسی آن محدود است؛ دسترسی groups.read را بررسی کنید.")
            raise
    def lookup(self,name):
        for path in ("/api/user/by-username/","/api/user/"):
            try:
                r=self.call(path+name)
                if isinstance(r,dict) and r.get("username")==name: return r
            except Fault as e:
                if e.status not in (404,405): raise
        return None
    def provision(self, payload):
        name=payload["username"]
        r=self.lookup(name)
        if r is not None and r.get("note") != payload.get("note") and re.fullmatch(r"[0-9]{5}",name): raise RemarkConflict()
        if r is None:
            try: r=self.call("/api/user","POST",payload)
            except Fault as e:
                if e.status==409: r=self.lookup(name)
                else: raise
        if not isinstance(r,dict) or r.get("username")!=name: raise Fault(502)
        if not r.get("subscription_url"): r=self.lookup(name) or r
        if re.fullmatch(r"[0-9]{5}",name) and r.get("note") != payload.get("note"): raise RemarkConflict()
        if int(r.get("data_limit") or 0)!=payload["data_limit"]: raise Invalid("حجم برگشتی پنل با پلن یکسان نیست؛ مدیر بررسی کند.")
        exp=r.get("expire")
        try:
            actual=float(exp) if isinstance(exp,(int,float)) else datetime.fromisoformat(str(exp).replace("Z","+00:00")).timestamp()
            if abs(actual-payload["expire"])>60: raise ValueError()
        except (ValueError,TypeError,OverflowError): raise Invalid("انقضای برگشتی پنل معتبر نیست؛ مدیر بررسی کند.")
        return sub_link(r.get("subscription_url"),self.s["domain"])

SCHEMA = """
CREATE TABLE IF NOT EXISTS users(id INTEGER PRIMARY KEY, username TEXT, name TEXT, blocked INTEGER NOT NULL DEFAULT 0, allowance INTEGER, epoch INTEGER NOT NULL DEFAULT 0);
CREATE TABLE IF NOT EXISTS servers(id INTEGER PRIMARY KEY, base TEXT NOT NULL, api TEXT NOT NULL, domain TEXT NOT NULL, login TEXT NOT NULL, password TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS plans(id INTEGER PRIMARY KEY AUTOINCREMENT, server INTEGER NOT NULL REFERENCES servers(id), title TEXT NOT NULL, bytes INTEGER NOT NULL, days INTEGER NOT NULL, cap INTEGER NOT NULL, groups TEXT NOT NULL, active INTEGER NOT NULL DEFAULT 1);
CREATE TABLE IF NOT EXISTS claims(id INTEGER PRIMARY KEY AUTOINCREMENT, uid INTEGER NOT NULL, plan INTEGER NOT NULL, epoch INTEGER NOT NULL, remark TEXT UNIQUE NOT NULL, payload TEXT NOT NULL, server INTEGER NOT NULL, title TEXT NOT NULL, status TEXT NOT NULL, link TEXT, created INTEGER NOT NULL);
CREATE INDEX IF NOT EXISTS claims_count ON claims(uid,plan,epoch,status);
CREATE TABLE IF NOT EXISTS buttons(id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, body TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS kv(k TEXT PRIMARY KEY,v TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS admins(id INTEGER PRIMARY KEY);
CREATE TABLE IF NOT EXISTS outbox(id INTEGER PRIMARY KEY AUTOINCREMENT, uid INTEGER NOT NULL, body TEXT NOT NULL, next INTEGER NOT NULL DEFAULT 0, attempts INTEGER NOT NULL DEFAULT 0);
"""
def migrate(d):
    cols={r[1] for r in d.execute("PRAGMA table_info(servers)")}
    for name,definition in (("tls_pin","TEXT"),("enabled","INTEGER NOT NULL DEFAULT 1"),("deleted","INTEGER NOT NULL DEFAULT 0"),("revision","INTEGER NOT NULL DEFAULT 0")):
        if name not in cols: d.execute("ALTER TABLE servers ADD COLUMN "+name+" "+definition)
    if "link_verified" not in {r[1] for r in d.execute("PRAGMA table_info(claims)")}:
        d.execute("ALTER TABLE claims ADD COLUMN link_verified INTEGER NOT NULL DEFAULT 0")
    cols={r[1] for r in d.execute("PRAGMA table_info(outbox)")}
    if "kind" not in cols:
        d.execute("ALTER TABLE outbox ADD COLUMN kind TEXT NOT NULL DEFAULT 'message'")
        # Existing reports were stored alongside ordinary broadcasts.
        d.execute("UPDATE outbox SET kind='report' WHERE body LIKE '👤 کاربر جدید%' OR body LIKE '🎁 اشتراک تست%' OR body LIKE '⚠️%'")
    if "last_error" not in cols:
        d.execute("ALTER TABLE outbox ADD COLUMN last_error TEXT NOT NULL DEFAULT ''")
    d.execute("CREATE INDEX IF NOT EXISTS outbox_ready ON outbox(kind,next,id)")
    d.commit()

def open_db(path):
    d=sqlite3.connect(path)
    d.row_factory=sqlite3.Row
    d.execute("PRAGMA journal_mode=WAL")
    d.execute("PRAGMA foreign_keys=ON")
    d.executescript(SCHEMA)
    migrate(d)
    return d

def reserve(d, uid, pid):
    with d:
        d.execute("BEGIN IMMEDIATE")
        user=d.execute("SELECT * FROM users WHERE id=?",(uid,)).fetchone()
        p=d.execute("SELECT p.* FROM plans p JOIN servers s ON s.id=p.server WHERE p.id=? AND p.active=1 AND s.enabled=1 AND s.deleted=0",(pid,)).fetchone()
        if not user or user["blocked"]: raise Invalid("دسترسی شما محدود شده است.")
        if not p: raise Invalid("این پلن یا سرور آن در حال حاضر فعال نیست.")
        pending=d.execute("SELECT * FROM claims WHERE uid=? AND plan=? AND status='pending' ORDER BY id LIMIT 1",(uid,pid)).fetchone()
        if pending: return pending
        used=d.execute("SELECT count(*) FROM claims WHERE uid=? AND plan=? AND epoch=? AND status='done'",(uid,pid,user["epoch"])).fetchone()[0]
        cap=p["cap"] if user["allowance"] is None else user["allowance"]
        if cap!=-1 and used>=cap:
            last=d.execute("SELECT * FROM claims WHERE uid=? AND plan=? AND epoch=? AND status='done' ORDER BY id DESC LIMIT 1",(uid,pid,user["epoch"])).fetchone()
            return last if last else None
        occupied={r[0] for r in d.execute("SELECT remark FROM claims WHERE length(remark)=5")}
        if len(occupied)>=90000: raise Invalid("ظرفیت ریمارک پنج رقمی پر شده؛ به مدیر اطلاع دهید.")
        start=secrets.randbelow(90000)
        for i in range(90000):
            name=str(10000+(start+i)%90000)
            if name not in occupied: break
        payload={"username":name,"status":"active","expire":int(time.time())+p["days"]*86400,"data_limit":panel_bytes(p["bytes"]),"data_limit_reset_strategy":"no_reset","group_ids":json.loads(p["groups"]),"note":"Telegram trial "+str(uid)+" "+secrets.token_hex(16)}
        cur=d.execute("INSERT INTO claims(uid,plan,epoch,remark,payload,server,title,status,created) VALUES(?,?,?,?,?,?,?,'pending',?)",(uid,pid,user["epoch"],name,json.dumps(payload),p["server"],p["title"],int(time.time())))
        return d.execute("SELECT * FROM claims WHERE id=?",(cur.lastrowid,)).fetchone()

def button_label(t,v):
    # Keep user-supplied emoji; supply a useful icon on plain dynamic labels.
    if any(unicodedata.category(x)=="So" or 0x1F1E6<=ord(x)<=0x1F1FF for x in t): return t
    if t=="قبلی": return "◀️ "+t
    if t=="بعدی": return "▶️ "+t
    icon="🔘"
    if v.startswith(("a:plan:","claim:")): icon="📦"
    elif v.startswith(("a:choose:","a:server:")): icon="🖥"
    elif v.startswith("a:user:"): icon="👤"
    return icon+" "+t
def kb(rows):
    return {"inline_keyboard":[[menu_button(t,v) for t,v in row] for row in rows]}
def one(items): return [[x] for x in items]
BACK=[("🔙 بازگشت","a:home")]
class Bot:
    def __init__(self,cfg,db):
        self.cfg=cfg; self.db=db; self.owner=int(cfg["admin_id"]); self.actor=self.owner; self.wizards={}
        self.delivery=ThreadPoolExecutor(max_workers=1,thread_name_prefix="messages")
        self.report_workers=ThreadPoolExecutor(max_workers=4,thread_name_prefix="reports")
        self.ack=ThreadPoolExecutor(max_workers=2,thread_name_prefix="ack")
        self.inflight={}
        self.panel_workers=ThreadPoolExecutor(max_workers=4,thread_name_prefix="panel")
        self.pending_logins={}
        self.menu_messages={}
        self.ui=threading.local()
        self.url="https://api.telegram.org/bot"+cfg["token"]+"/"
    @property
    def admin(self): return self.actor
    @property
    def wizard(self): return self.wizards.get(self.actor)
    @wizard.setter
    def wizard(self,value):
        if value is None: self.wizards.pop(self.actor,None)
        else: self.wizards[self.actor]=value
    def admin_ids(self):
        return sorted({self.owner,*[r["id"] for r in self.q("SELECT id FROM admins")]})
    def is_admin(self,uid):
        return uid==self.owner or self.row("SELECT 1 FROM admins WHERE id=?",(uid,)) is not None
    def get(self,k,default=""):
        r=self.row("SELECT v FROM kv WHERE k=?",(k,))
        return r["v"] if r else default
    def put(self,k,v):
        self.write("INSERT OR REPLACE INTO kv(k,v) VALUES(?,?)",(k,str(v)))
    def report(self,body):
        self.db.executemany("INSERT INTO outbox(uid,body,kind) VALUES(?,?,'report')",[(uid,body) for uid in self.admin_ids()])
    def cipher(self):
        key=hashlib.sha256(b"raman-backup-v1\0"+self.cfg["token"].encode()).digest()
        return Fernet(base64.urlsafe_b64encode(key))
    def backup_bytes(self):
        with tempfile.TemporaryDirectory() as tmp:
            path=os.path.join(tmp,"snapshot.sqlite3")
            with sqlite3.connect(path) as dest:
                self.db.backup(dest)
            if os.path.getsize(path)>13*1024*1024: raise Invalid("حجم دیتابیس برای بازیابی تلگرامی بیش از حد مجاز است.")
            with open(path,"rb") as f: data=BACKUP_MAGIC+self.cipher().encrypt(f.read())
        if len(data)>BACKUP_LIMIT: raise Invalid("حجم بکاپ بیش از حد مجاز است.")
        return data
    def send_document(self,uid,data):
        boundary=secrets.token_hex(24)
        filename="ramantest-"+datetime.now(timezone.utc).strftime("%Y%m%d-%H%M%S")+".raman"
        head=("--"+boundary+"\r\nContent-Disposition: form-data; name=\"chat_id\"\r\n\r\n"+str(uid)+"\r\n--"+boundary+"\r\nContent-Disposition: form-data; name=\"document\"; filename=\""+filename+"\"\r\nContent-Type: application/octet-stream\r\n\r\n").encode()
        tail=("\r\n--"+boundary+"--\r\n").encode()
        try:
            req=Request(self.url+"sendDocument",data=head+data+tail,headers={"Content-Type":"multipart/form-data; boundary="+boundary},method="POST")
            with opener.open(req,timeout=60) as f: r=json.load(f)
            if not r.get("ok"): raise Fault(502)
        except HTTPError as e: raise Fault(e.code) from None
        except (OSError,ValueError): raise Fault() from None
    def download_backup(self,doc):
        if not doc.get("file_id") or int(doc.get("file_size",BACKUP_LIMIT+1))>BACKUP_LIMIT: raise Invalid("فایل بکاپ معتبر و کوچک‌تر از ۱۹ مگابایت ارسال کنید.")
        info=self.tg("getFile",file_id=doc["file_id"])
        path=info.get("file_path","")
        if not re.fullmatch(r"[A-Za-z0-9_./-]+",path) or ".." in path or path.startswith("/"): raise Invalid("مسیر فایل نامعتبر است.")
        try:
            url="https://api.telegram.org/file/bot"+self.cfg["token"]+"/"+path
            with opener.open(url,timeout=60) as f: data=f.read(BACKUP_LIMIT+1)
        except (OSError,HTTPError): raise Fault() from None
        if len(data)>BACKUP_LIMIT: raise Invalid("فایل بزرگ‌تر از حد مجاز است.")
        return data
    def restore_bytes(self,data):
        if len(data)>BACKUP_LIMIT or not data.startswith(BACKUP_MAGIC): raise Invalid("فرمت فایل بکاپ معتبر نیست.")
        try: raw=self.cipher().decrypt(data[len(BACKUP_MAGIC):])
        except InvalidToken: raise Invalid("بکاپ نامعتبر است یا با توکن همین ربات ساخته نشده است.")
        if not raw.startswith(b"SQLite format 3\x00"): raise Invalid("دیتابیس بکاپ معتبر نیست.")
        with tempfile.TemporaryDirectory() as tmp:
            path=os.path.join(tmp,"restore.sqlite3")
            with open(path,"wb") as f: f.write(raw)
            source=sqlite3.connect(path)
            try:
                source.execute("PRAGMA trusted_schema=OFF")
                if source.execute("PRAGMA integrity_check").fetchone()[0]!="ok": raise Invalid("دیتابیس بکاپ خراب است.")
                expected={"users","servers","plans","claims","buttons","kv","outbox","admins"}
                actual={r[0] for r in source.execute("SELECT name FROM sqlite_master WHERE type='table'")}
                if not expected.issubset(actual): raise Invalid("ساختار بکاپ با این نسخه سازگار نیست.")
                if source.execute("PRAGMA foreign_key_check").fetchone(): raise Invalid("ارتباط جداول بکاپ معتبر نیست.")
                offset=self.get("offset","0")
                # Save a local pre-restore snapshot for emergency recovery.
                folder=os.environ.get("RAMAN_DATA",ROOT)
                os.makedirs(folder,mode=0o700,exist_ok=True)
                pre=os.path.join(folder,"before-restore-"+secrets.token_hex(6)+".sqlite3")
                with sqlite3.connect(pre) as dest: self.db.backup(dest)
                source.backup(self.db)
                migrate(self.db)
                with self.db:
                    self.db.execute("DELETE FROM outbox")
                    self.db.execute("INSERT OR REPLACE INTO kv(k,v) VALUES('offset',?)",(offset,))
                    self.db.execute("INSERT OR REPLACE INTO kv(k,v) VALUES('backup_last',?)",(str(int(time.time())),))
                    self.db.execute("UPDATE users SET blocked=0 WHERE id=?",(self.owner,))
                self.wizards.clear()
                # Discard completion bookkeeping for a pre-restore delivery.
                for _,future in self.inflight.values(): future.cancel()
                self.inflight.clear()
                self.pending_logins.clear()
            except sqlite3.Error: raise Invalid("فایل دیتابیس قابل بازیابی نیست.") from None
            finally: source.close()
    def backup_menu(self):
        self.wizard=None
        n=int(self.get("backup_minutes","0"))
        status=("فعال؛ هر "+str(n)+" دقیقه") if n else "غیرفعال"
        self.send(self.admin,"💾 بکاپ\nوضعیت خودکار: "+status+"\nفایل رمزگذاری شده فقط با توکن همین ربات قابل بازیابی است.",one([("⏱ تنظیم بکاپ خودکار","a:backupauto"),("♻️ بازگردانی بکاپ","a:restore"),("📥 بکاپ دستی همین الان","a:backupnow"),BACK[0]]))
    def auto_backup(self):
        n=int(self.get("backup_minutes","0"))
        now=int(time.time())
        if not n or now<int(self.get("backup_last","0"))+n*60 or now<int(self.get("backup_retry","0")): return
        try: data=self.backup_bytes()
        except Exception as e:
            self.put("backup_retry",now+300)
            with self.db: self.report("⚠️ تهیه بکاپ خودکار ناموفق بود.")
            log.warning("Backup creation failed: %s",type(e).__name__)
            return
        sent=0
        for uid in self.admin_ids():
            try: self.send_document(uid,data); sent+=1
            except Fault: log.warning("Backup delivery failed for admin %s",uid)
        if sent:
            self.put("backup_last",now)
            if sent<len(self.admin_ids()):
                with self.db: self.report("⚠️ بکاپ خودکار برای بعضی ادمین‌ها ارسال نشد؛ باید /start زده باشند.")
        else: self.put("backup_retry",now+300)
    def admin_menu(self,page=0):
        self.wizard=None
        ids=[uid for uid in self.admin_ids() if uid!=self.owner]
        rows=one([("➕ افزودن ادمین","a:addadmin")]+[("🗑 حذف "+str(uid),"a:deladmin:"+str(uid)) for uid in ids[page*20:(page+1)*20]])
        nav=[]
        if page>0: nav.append(("قبلی","a:admins:"+str(page-1)))
        if (page+1)*20<len(ids): nav.append(("بعدی","a:admins:"+str(page+1)))
        if nav: rows.append(nav)
        self.send(self.admin,"👮 ادمین‌ها\nمدیر اصلی: "+str(self.owner)+"\nتعداد ادمین‌های اضافی: "+str(len(ids))+"\nهمه ادمین‌ها دسترسی کامل دارند؛ مدیر اصلی قابل حذف نیست.",rows+one(BACK))
    def tg(self,method,**kw):
        if method in ("sendMessage","editMessageText") and "parse_mode" not in kw:
            plain, spans=rich_text(kw["text"])
            kw["text"]=plain[:4096]
            cap=len(kw["text"].encode("utf-16-le"))//2
            spans=[e for e in spans if e["offset"]+e["length"]<=cap]
            if spans: kw["entities"]=spans
        try:
            r=http(self.url+method,"POST",kw,timeout=35 if method=="getUpdates" else 8)
        except Fault as e:
            if e.status!=400 or e.not_modified: raise
            changed=bool(kw.pop("entities",None))
            for row in kw.get("reply_markup",{}).get("inline_keyboard",[]):
                for button in row:
                    if button.pop("icon_custom_emoji_id",None): changed=True
            if not changed: raise
            r=http(self.url+method,"POST",kw,timeout=8)
        if not isinstance(r,dict) or not r.get("ok"): raise Fault(502)
        return r["result"]
    @contextmanager
    def menu_context(self,uid,callback_id=None):
        old=(getattr(self.ui,"uid",None),getattr(self.ui,"callback_id",None),getattr(self.ui,"answered",False))
        self.ui.uid=uid; self.ui.callback_id=callback_id; self.ui.answered=False
        try: yield
        finally: self.ui.uid,self.ui.callback_id,self.ui.answered=old
    def notify(self,uid,body,rows=None):
        # Reports, private messages and broadcasts must always be independent.
        kw={"chat_id":uid,"text":str(body),"link_preview_options":{"is_disabled":True}}
        if rows is not None: kw["reply_markup"]=kb(rows)
        return self.tg("sendMessage",**kw)
    def send(self,uid,body,rows=None):
        if getattr(self.ui,"uid",None)!=uid: return self.notify(uid,body,rows)
        if rows is None:
            rows=one([("❌ لغو","a:home")]) if self.wizards.get(uid) else one([("🔙 بازگشت","home")])
        kw={"chat_id":uid,"text":str(body),"link_preview_options":{"is_disabled":True},"reply_markup":kb(rows)}
        mid=self.menu_messages.get(uid)
        if mid:
            try: return self.tg("editMessageText",message_id=mid,**kw)
            except Fault as e:
                if e.not_modified: return {"message_id":mid}
                if e.status!=400: raise
                # A deleted/expired/non-text menu cannot be edited.
                log.info("Menu edit unavailable uid=%s; creating replacement",uid)
        result=self.tg("sendMessage",**kw)
        if isinstance(result,dict) and result.get("message_id"): self.menu_messages[uid]=result["message_id"]
        return result
    def answer_ui(self,text=None,alert=False):
        cb=getattr(self.ui,"callback_id",None)
        if not cb or getattr(self.ui,"answered",False): return False
        self.ui.answered=True
        if text is None:
            self.ack.submit(self.acknowledge,cb)
            return True
        try:
            self.tg("answerCallbackQuery",callback_query_id=cb,text=text,show_alert=alert,cache_time=0)
            return True
        except Fault: return False
    def quota_warning(self,uid):
        text=self.get("quota_warning",DEFAULT_QUOTA_WARNING)
        if not EMOJI.search(text) and len(text.encode("utf-16-le"))//2<=200 and self.answer_ui(text,True): return
        self.answer_ui()
        return self.send(uid,text,one([("🔙 بازگشت","home")]))
    def trial_colors(self, markup):
        prefs = getattr(self.ui, "colors", {})
        if not prefs or not markup:
            return
        rows = markup.get("inline_keyboard", [])
        def find(key):
            return prefs.get(hashlib.sha256(key.encode()).hexdigest()[:20])
        if any(b.get("callback_data","").startswith(("rt:a:","rtc:a:")) and b["callback_data"] not in ("rt:a:home","rtc:a:home")
               or b.get("callback_data") == "botSettings" for row in rows for b in row):
            return
        for row in rows:
            for b in row:
                cb = b.get("callback_data","")
                if cb.startswith(("rt:a:","rtc:a:")): continue
                text = b.get("text","").strip()
                group = "trial"
                if "copy_text" in b: group = "copy"
                elif "#ng:" in b.get("url",""): group = "ng"
                elif "#box:" in b.get("url",""): group = "box"
                elif cb.startswith(("rt:claim:","rtc:claim:")): group = "tplan"
                elif cb == "mainMenu" or "بازگشت" in text: group = "back"
                color = find("label:"+text) or find("group:"+group) or find("group:all")
                if color in ("success","primary","danger"): b["style"] = color
                elif color == "default": b.pop("style",None)

    def show_install_buttons(self):
        return self.get("show_install_buttons","1")=="1"

    def send_trial(self,uid,c,link,repeat=False):
        p=json.loads(c["payload"])
        title="✅ اشتراک تست شما آماده است" if not repeat else "🎁 اشتراک تست قبلی شما (سهمیه این پلن تمام شده است)"
        details=title+"\n\nریمارک: "+c["remark"]+"\nحجم: "+panel_size(p["data_limit"])+"\nانقضا (به وقت ایران): "+iran_time(p["expire"])
        caption=html.escape(details)+"\n\n🔗 لینک اشتراک:\n<code>"+html.escape(link)+"</code>"
        markup=copy_markup(link,self.cfg.get("bot_url","") if self.show_install_buttons() else "")
        self.trial_colors(markup)
        separate=len((details+"\n\n🔗 لینک اشتراک:\n"+link).encode("utf-16-le"))//2>1024
        try:
            png=qr_png(link)
            fields={"chat_id":str(uid),"caption":html.escape(details) if separate else caption,"parse_mode":"HTML"}
            if markup and not separate: fields["reply_markup"]=json.dumps(markup,ensure_ascii=False)
            try:
                with requests.post(self.url+"sendPhoto",data=fields,files={"photo":("subscription.png",png,"image/png")},timeout=(4,15),allow_redirects=False) as response:
                    if response.status_code!=200 or not response.json().get("ok"): raise Fault(response.status_code)
            except (requests.exceptions.RequestException,ValueError): raise Fault() from None
        except (Fault,ValueError,qrcode.exceptions.DataOverflowError,OSError) as e:
            log.warning("Trial QR delivery failed: %s",type(e).__name__)
            separate=True
        if separate:
            kw={"chat_id":uid,"text":caption,"parse_mode":"HTML","link_preview_options":{"is_disabled":True}}
            if markup: kw["reply_markup"]=markup
            try:
                return self.tg("sendMessage",**kw)
            except Fault as e:
                if e.status!=400 or not markup: raise
                kw.pop("reply_markup",None)
                return self.tg("sendMessage",**kw)
    def recover_trial_link(self,c):
        if c["link_verified"] and c["link"]: return c["link"]
        s=self.row("SELECT * FROM servers WHERE id=? AND deleted=0",(c["server"],))
        if not s: raise Invalid("سرور اشتراک قبلی در دسترس نیست.")
        p=json.loads(c["payload"])
        r=Panel(s).lookup(p["username"])
        if not r or r.get("username")!=p["username"] or r.get("note")!=p.get("note"):
            raise Invalid("اشتراک قبلی در پنل تأیید نشد؛ مدیر بررسی کند.")
        link=sub_link(r.get("subscription_url"),s["domain"])
        self.write("UPDATE claims SET link=?,link_verified=1 WHERE id=?",(link,c["id"]))
        return link
    def q(self,sql,args=()): return self.db.execute(sql,args).fetchall()
    def row(self,sql,args=()): return self.db.execute(sql,args).fetchone()
    def write(self,sql,args=()):
        with self.db: return self.db.execute(sql,args)
    def queue(self,uid,body):
        self.write("INSERT INTO outbox(uid,body) VALUES(?,?)",(uid,body))
    def drain(self):
        # SQLite belongs to the polling thread. Reports and broadcasts have
        # separate bounded workers so a broadcast never blocks admin reports.
        now=int(time.time())
        for key,(r,f) in list(self.inflight.items()):
            if not f.done(): continue
            self.inflight.pop(key,None)
            if not self.row("SELECT 1 FROM outbox WHERE id=?",(r["id"],)): continue
            is_report=r["kind"]=="report"
            if is_report and not self.is_admin(r["uid"]):
                self.write("DELETE FROM outbox WHERE id=?",(r["id"],))
                continue
            try: f.result()
            except Exception as e:
                status=e.status if isinstance(e,Fault) else 0
                error="HTTP "+str(status) if status else "network error"
                log.warning("Outbox delivery failed kind=%s uid=%s attempt=%s status=%s",r["kind"],r["uid"],r["attempts"]+1,error)
                if not is_report and (status in (400,403) or r["attempts"]>=8):
                    self.write("DELETE FROM outbox WHERE id=?",(r["id"],))
                else:
                    delay=min(3600 if is_report else 300,5*2**min(r["attempts"],10))
                    if is_report and status in (400,403): delay=max(300,delay)
                    with self.db:
                        self.db.execute("UPDATE outbox SET attempts=attempts+1,next=?,last_error=? WHERE id=?",(now+delay,error,r["id"]))
                        if is_report:
                            self.db.execute("INSERT OR REPLACE INTO kv(k,v) VALUES(?,?)",("report_error:"+str(r["uid"]),error))
            else:
                with self.db:
                    self.db.execute("DELETE FROM outbox WHERE id=?",(r["id"],))
                    if is_report:
                        self.db.executemany("INSERT OR REPLACE INTO kv(k,v) VALUES(?,?)",[("report_last:"+str(r["uid"]),str(now)),("report_error:"+str(r["uid"]),"")])
                if is_report: log.info("Admin report delivered uid=%s",r["uid"])
        # One outstanding report per admin, up to four admins in parallel.
        slots=4-sum(key[0]=="report" for key in self.inflight)
        if slots>0:
            admins=set(self.admin_ids())
            for r in self.q("SELECT o.* FROM outbox o JOIN (SELECT uid,min(id) id FROM outbox WHERE kind='report' AND next<=? GROUP BY uid) ready ON o.id=ready.id ORDER BY o.id",(now,)):
                if r["uid"] not in admins:
                    self.write("DELETE FROM outbox WHERE id=?",(r["id"],))
                    continue
                key=("report",r["uid"])
                if key in self.inflight: continue
                self.inflight[key]=(r,self.report_workers.submit(self.send,r["uid"],r["body"]))
                slots-=1
                if slots<=0: break
        key=("message",0)
        if key not in self.inflight:
            r=self.row("SELECT * FROM outbox WHERE kind='message' AND next<=? ORDER BY id LIMIT 1",(now,))
            if r: self.inflight[key]=(r,self.delivery.submit(self.send,r["uid"],r["body"]))
    def reports_menu(self,uid):
        n=self.row("SELECT count(*) n FROM outbox WHERE kind='report' AND uid=?",(uid,))["n"]
        last=self.get("report_last:"+str(uid))
        when=datetime.fromtimestamp(int(last),timezone.utc).strftime("%Y-%m-%d %H:%M:%S UTC") if last else "هنوز ثبت نشده"
        err=self.get("report_error:"+str(uid)) or "ندارد"
        self.send(uid,"📊 گزارش مدیر\nوضعیت: فعال ✅\nگزارش‌های در صف شما: "+str(n)+"\nآخرین ارسال موفق: "+when+"\nآخرین خطای ارسال: "+err,one([("🔔 ارسال گزارش آزمایشی","a:reporttest"),("🔄 تلاش مجدد گزارش‌های معوق","a:reportretry"),("🔙 بازگشت","a:home")]))
    def start_edit_login(self,uid,s):
        r=self.server_row(s["edit_id"])
        if r["revision"]!=s["revision"]: raise Invalid("تنظیمات سرور تغییر کرده؛ دوباره وارد منو شوید.")
        if uid in self.pending_logins: raise Invalid("بررسی قبلی هنوز در حال انجام است.")
        w={"step":"edit_password","server":s}
        self.wizard=w
        self.pending_logins[uid]=(w,s,self.panel_workers.submit(self.login_panel,s))
        return self.send(uid,"🔄 در حال بررسی تنظیمات جدید؛ اطلاعات قبلی تا تأیید ورود حفظ می‌شوند.",one([("❌ لغو","a:home")]))
    def login_panel(self,s):
        if s.get("tls_pin"):
            base="https://"+urlsplit(s["base"]).netloc
            pin=s["tls_pin"]
        else:
            base,pin=tls_probe("https://"+urlsplit(s["base"]).netloc)
            if pin: raise PinRequired(pin)
        panel=Panel({**s,"base":base,"api":base,"tls_pin":pin})
        panel.login(discover=True)
        return base,panel.base,pin
    def finish_logins(self):
        for uid,(wizard,s,future) in list(self.pending_logins.items()):
            if not future.done(): continue
            self.pending_logins.pop(uid,None)
            if not self.is_admin(uid) or self.wizards.get(uid) is not wizard: continue
            self.actor=uid
            with self.menu_context(uid):
                try:
                    base,api,pin=future.result()
                except PinRequired as e:
                    self.ask("tls_confirm","پنل روی HTTPS است اما گواهی برای IP معتبر نیست.\nSHA-256:\n"+e.pin+"\nاثر انگشت را مستقیماً روی سرور پنل بررسی کنید. اگر یکسان است، همان اثر انگشت را اینجا ارسال کنید. رمز قبل از این تأیید به پنل ارسال نشده است.",server=s,pin=e.pin)
                except Fault as e:
                    if e.status in (401,403):
                        self.send(uid,"ورود پنل رد شد؛ نام کاربری یا رمز عبور را بررسی کنید. رمز را دوباره بفرستید یا لغو کنید.")
                    else:
                        self.send(uid,"خطای ارتباط: "+str(e)+"\nرمز را دوباره بفرستید یا برای تغییر آدرس، لغو کنید.")
                except Exception:
                    self.send(uid,"خطای بررسی پنل؛ دوباره تلاش کنید.")
                else:
                    if s.get("edit_id"):
                        r=self.row("SELECT * FROM servers WHERE id=? AND deleted=0 AND revision=?",(s["edit_id"],s["revision"]))
                        if not r:
                            self.wizard=None; self.send(uid,"تنظیمات سرور تغییر کرده؛ تغییر جدید ذخیره نشد."); continue
                        if urlsplit(r["base"]).netloc!=urlsplit(base).netloc and self.row("SELECT 1 FROM claims WHERE server=? AND status='pending' LIMIT 1",(r["id"],)):
                            self.wizard=None; self.send(uid,"درخواست صدور نیمه‌تمام ایجاد شده؛ تغییر IP ذخیره نشد."); continue
                        self.write("UPDATE servers SET base=?,api=?,domain=?,login=?,password=?,tls_pin=?,revision=revision+1 WHERE id=?",(base,api,s["domain"],s["login"],s["password"],pin,r["id"]))
                        self.send(uid,"✅ تنظیمات سرور تغییر کرد و ورود API تأیید شد.")
                        self.server_menu(r["id"]); continue
                    self.write("INSERT INTO servers(base,api,domain,login,password,tls_pin) VALUES(?,?,?,?,?,?)",(base,api,s["domain"],s["login"],s["password"],pin))
                    self.wizard=None
                    self.send(uid,"✅ سرور ثبت شد و ورود API تأیید شد.")
                    self.servers()
    def delete_password_message(self,uid,message_id):
        try: self.tg("deleteMessage",chat_id=uid,message_id=message_id)
        except Fault: pass
    def acknowledge(self,callback_id):
        try: self.tg("answerCallbackQuery",callback_query_id=callback_id)
        except Fault: pass
    def register(self,u):
        uid=u["id"]; un=u.get("username",""); name=u.get("first_name","")+" "+u.get("last_name","")
        with self.db:
            cur=self.db.execute("INSERT OR IGNORE INTO users(id,username,name) VALUES(?,?,?)",(uid,un,name.strip()))
            if cur.rowcount and not self.is_admin(uid):
                self.report("👤 کاربر جدید وارد ربات شد\nآیدی عددی: "+str(uid)+"\nنام کاربری: "+("@"+un if un else "ندارد"))
            self.db.execute("UPDATE users SET username=?,name=? WHERE id=?",(un,name.strip(),uid))
    def home(self,uid,page=0):
        page=max(0,page)
        custom=self.q("SELECT * FROM buttons ORDER BY id LIMIT 20 OFFSET ?",(page*20,))
        total=self.row("SELECT count(*) n FROM buttons")["n"]
        rows=one([("🎁 اشتراک تست","trial")]+[(r["title"],"b:"+str(r["id"])) for r in custom])
        nav=[]
        if page: nav.append(("قبلی","h:"+str(page-1)))
        if (page+1)*20<total: nav.append(("بعدی","h:"+str(page+1)))
        if nav: rows.append(nav)
        if self.is_admin(uid): rows+=one([("⚙️ مدیریت","a:home")])
        self.send(uid,self.get("welcome","به ربات خوش آمدید 🌱\nگزینه مورد نظر را انتخاب کنید."),rows)
    def admin_home(self):
        self.wizard=None
        self.send(self.admin,"⚙️ پنل مدیریت",one([("🖥 تنظیمات سرور","a:servers"),("🔘 مدیریت دکمه‌ها","a:buttons"),("👥 کاربران","a:users:0"),("📢 پیام همگانی","a:broadcast"),("📊 گزارش مدیر","a:reports"),("💾 بکاپ","a:backup"),("👮 ادمین","a:admins"),("🔙 منوی اصلی","home")]))
    def servers(self):
        self.wizard=None
        self.send(self.admin,"تنظیمات سرور",one([("➕ افزودن سرور","a:addserver"),("➕ افزودن پلن","a:addplan"),("📋 پلن‌های اضافه‌شده","a:plans"),("🔄 ریست تمامی کاربران","a:resetall"),("🖥 سرورهای ثبت‌شده","a:serverlist"),BACK[0]]))
    def serverlist(self,page=0):
        page=max(0,page)
        rows=self.q("SELECT * FROM servers WHERE deleted=0 ORDER BY id LIMIT 15 OFFSET ?",(page*15,))
        total=self.row("SELECT count(*) n FROM servers WHERE deleted=0")["n"]
        buttons=one([(("🟢 " if r["enabled"] else "🔴 ")+urlsplit(r["base"]).netloc,"a:server:"+str(r["id"])) for r in rows])
        nav=[]
        if page: nav.append(("قبلی","a:serverlist:"+str(page-1)))
        if (page+1)*15<total: nav.append(("بعدی","a:serverlist:"+str(page+1)))
        if nav: buttons.append(nav)
        return self.send(self.admin,"سرورهای ثبت‌شده: "+str(total),buttons+one([("🔙 بازگشت","a:servers")]))
    def server_row(self,sid):
        r=self.row("SELECT * FROM servers WHERE id=? AND deleted=0",(sid,))
        if not r: raise Invalid("سرور یافت نشد یا حذف شده است.")
        return r
    def server_menu(self,sid,notice=""):
        r=self.server_row(sid); s=str(sid)
        n=self.row("SELECT count(*) n FROM plans WHERE server=? AND active=1",(sid,))["n"]
        body="🖥 تنظیمات سرور\nIP و پورت: "+urlsplit(r["base"]).netloc+"\nدامنه ساب: "+r["domain"]+"\nنام کاربری: "+r["login"]+"\nرمز: ••••••••\nپروتکل: "+urlsplit(r["api"]).scheme.upper()+"\nوضعیت: "+("فعال 🟢" if r["enabled"] else "غیرفعال 🔴")+"\nپلن‌ها: "+str(n)
        rows=one([("✏️ تغییر IP و پورت","a:serveredit:"+s+":base"),("✏️ تغییر دامنه ساب","a:serveredit:"+s+":domain"),("✏️ تغییر نام کاربری","a:serveredit:"+s+":login"),("🔑 تغییر رمز عبور","a:serveredit:"+s+":password"),("🔄 تعویض گروه","a:sg:"+s),("🔴 غیرفعال کردن" if r["enabled"] else "🟢 فعال کردن","a:servertoggle:"+s+":"+str(r["revision"])),("🗑 حذف سرور","a:serverdelete:"+s),("🔙 بازگشت","a:serverlist")])
        self.wizard=None
        return self.send(self.admin,notice+body,rows)
    def plans(self):
        rows=one([(r["title"],"a:plan:"+str(r["id"])) for r in self.q("SELECT * FROM plans WHERE active=1 ORDER BY id")])
        self.send(self.admin,"پلن‌های فعال",rows+one([("🔙 بازگشت","a:servers")]))
    def plan(self,pid):
        p=self.row("SELECT * FROM plans WHERE id=? AND active=1",(pid,))
        if not p: raise Invalid("پلن پیدا نشد.")
        self.send(self.admin,p["title"]+"\nحجم: "+size(p["bytes"])+"\nمدت: "+str(p["days"])+" روز\nسقف هر کاربر: "+str(p["cap"]),one([("✏️ نام","a:edit:"+str(pid)+":title"),("✏️ حجم","a:edit:"+str(pid)+":bytes"),("✏️ مدت","a:edit:"+str(pid)+":days"),("✏️ محدودیت","a:edit:"+str(pid)+":cap"),("🗑 حذف","a:delplan:"+str(pid)),("🔙 بازگشت","a:plans")]))
    def buttons(self,page=0):
        page=max(0,page)
        custom=self.q("SELECT * FROM buttons ORDER BY id LIMIT 20 OFFSET ?",(page*20,))
        total=self.row("SELECT count(*) n FROM buttons")["n"]
        rows=one([("✏️ تغییر متن استارت","a:welcome"),("⚠️ تغییر متن اتمام سهمیه","a:quota_text"),("➕ افزودن دکمه","a:addbutton")]+[("🗑 "+r["title"],"a:delbutton:"+str(r["id"])) for r in custom])
        nav=[]
        if page: nav.append(("قبلی","a:buttons:"+str(page-1)))
        if (page+1)*20<total: nav.append(("بعدی","a:buttons:"+str(page+1)))
        if nav: rows.append(nav)
        self.send(self.admin,"مدیریت دکمه‌ها؛ دکمه‌های سفارشی متن دلخواه نمایش می‌دهند.",rows+one(BACK))
    def users(self,page):
        page=max(0,page)
        rows=self.q("SELECT * FROM users ORDER BY id LIMIT 12 OFFSET ?",(page*12,))
        total=self.row("SELECT count(*) n FROM users")["n"]
        buttons=one([("🔎 سرچ کاربر","a:search")]+[(("🚫 " if r["blocked"] else "")+str(r["id"])+" "+(r["username"] or r["name"] or "")[:30],"a:user:"+str(r["id"])) for r in rows])
        nav=[]
        if page: nav.append(("قبلی","a:users:"+str(page-1)))
        if (page+1)*12<total: nav.append(("بعدی","a:users:"+str(page+1)))
        if nav: buttons.append(nav)
        self.send(self.admin,"تعداد کاربران: "+str(total),buttons+one(BACK))
    def user_usage(self,uid,epoch):
        return self.row("SELECT count(*) n FROM claims WHERE uid=? AND status='done' AND epoch=?",(uid,epoch))["n"]
    def user(self,uid):
        r=self.row("SELECT * FROM users WHERE id=?",(uid,))
        if not r: raise Invalid("کاربر پیدا نشد.")
        used=self.user_usage(uid,r["epoch"])
        cap=r["allowance"]; cap="طبق پلن" if cap is None else ("نامحدود" if cap==-1 else str(cap))
        text="آیدی: "+str(uid)+"\nنام: "+(r["name"] or "ندارد")+"\nنام کاربری: "+(r["username"] or "ندارد")+"\nوضعیت: "+("مسدود" if r["blocked"] else "فعال")+"\nتست‌های دوره فعلی: "+str(used)+"\nسقف اختصاصی هر پلن: "+cap
        s=str(uid)
        self.send(self.admin,text,one([("🔓 آنبلاک (رفع مسدودی)","a:unblock:"+s) if r["blocked"] else ("🚫 بلاک کاربر","a:block:"+s),("💬 پیام خصوصی","a:pm:"+s),("🔄 ریست تست","a:resetuser:"+s),("➕ محدودیت اختصاصی","a:allow:"+s),("🔙 کاربران","a:users:0")]))
    def ask(self,step,prompt,**data):
        self.wizard={"step":step,**data}
        self.send(self.admin,prompt,one([("❌ لغو","a:home")]))
    def trial(self,uid):
        rows=self.q("SELECT p.* FROM plans p JOIN servers s ON s.id=p.server WHERE p.active=1 AND s.enabled=1 AND s.deleted=0 ORDER BY p.id")
        if not rows: return self.send(uid,"در حال حاضر اشتراک تست فعال نیست.",one([("🔙 بازگشت","home")]))
        self.send(uid,"پلن تست رایگان را انتخاب کنید.",one([(r["title"]+" | "+size(r["bytes"])+" | "+str(r["days"])+" روز","claim:"+str(r["id"])) for r in rows]+[("🔙 بازگشت","home")]))
    def claim(self,uid,pid,retries=0):
        c=reserve(self.db,uid,pid)
        if c is None or c["status"]=="done": return self.quota_warning(uid)
        self.answer_ui()
        p=json.loads(c["payload"]); s=self.row("SELECT * FROM servers WHERE id=?",(c["server"],))
        try: link=Panel(s).provision(p)
        except RemarkConflict:
            self.write("UPDATE claims SET status='failed' WHERE id=?",(c["id"],))
            if retries<9: return self.claim(uid,pid,retries+1)
            with self.db: self.report("⚠️ ریمارک‌های تصادفی در پنل تکراری بودند؛ صدور تست انجام نشد.")
            return self.send(uid,"صدور تست ممکن نشد؛ دوباره تلاش کنید.")
        except (Fault,Invalid) as e:
            # Definitive validation/auth failures do not consume quota; ambiguous requests retain the same remark.
            if isinstance(e,Fault) and e.status in (400,401,403,422):
                self.write("UPDATE claims SET status='failed' WHERE id=?",(c["id"],))
            with self.db: self.report("⚠️ خطای صدور تست\nآیدی: "+str(uid)+"\nریمارک: "+c["remark"]+"\nخطا: "+str(e))
            return self.send(uid,"صدور تست کامل نشد. لطفاً بعداً دوباره همین پلن را انتخاب کنید.")
        with self.db:
            self.db.execute("UPDATE claims SET status='done',link=?,link_verified=1 WHERE id=?",(link,c["id"]))
            username=self.row("SELECT username FROM users WHERE id=?",(uid,))["username"]
            self.report("🎁 اشتراک تست جدید صادر شد\nآیدی عددی: "+str(uid)+"\nنام کاربری: "+("@"+username if username else "ندارد")+"\nریمارک: "+c["remark"]+"\nپلن: "+c["title"]+"\nحجم: "+panel_size(p["data_limit"])+"\nانقضا (به وقت ایران): "+iran_time(p["expire"]))
        self.drain()
        return self.send_trial(uid,c,link)
    def server_groups(self,uid,sid,target=None,page=0):
        r=self.server_row(sid)
        plans=self.q("SELECT id,title,groups FROM plans WHERE server=? AND active=1 ORDER BY id",(sid,))
        back=("🔙 بازگشت","a:server:"+str(sid))
        if not plans:
            return self.send(uid,"این سرور هنوز پلن تست فعال ندارد. هنگام افزودن پلن، گروه را انتخاب کنید.",one([back]))
        prefix="a:sg:"+str(sid)+":"
        if target is None and len(plans)>1:
            page=max(0,min(page,(len(plans)-1)//10))
            rows=one([("📋 "+p["title"]+" #"+str(p["id"]),prefix+str(p["id"])) for p in plans[page*10:page*10+10]])
            nav=[]
            if page: nav.append(("قبلی",prefix+"page:"+str(page-1)))
            if (page+1)*10<len(plans): nav.append(("بعدی",prefix+"page:"+str(page+1)))
            if nav: rows.append(nav)
            return self.send(uid,"🔄 گروه کدام پلن تغییر کند؟",rows+one([("همهٔ پلن‌های فعال این سرور",prefix+"all"),back]))
        if target is None: target=str(plans[0]["id"])
        chosen=[p for p in plans if target=="all" or str(p["id"])==target]
        if not chosen: raise Invalid("پلن فعال این سرور پیدا نشد.")
        options=list({g["id"]:g for g in Panel(r).groups()}.values())
        if not options: raise Invalid("گروه فعالی برای انتخاب پیدا نشد.")
        current=[set(json.loads(p["groups"])) for p in chosen]
        allowed={g["id"] for g in options}
        same=all(x==current[0] for x in current)
        label=chosen[0]["title"] if target!="all" else "همهٔ پلن‌های فعال این سرور ("+str(len(chosen))+")"
        if not same: label+="\nگروه‌های فعلی متفاوت‌اند. انتخاب جدید جایگزین گروه‌های همهٔ این پلن‌ها می‌شود."
        if any(x-allowed for x in current): label+="\nگروه‌های خارج از فهرست پنل پس از ذخیره حذف می‌شوند."
        self.wizard={"step":"groups","sid":sid,"revision":r["revision"],"options":options,
                     "selected":current[0]&allowed if same else set(),"page":0,"nonce":secrets.token_hex(5),
                     "editing":{p["id"]:p["groups"] for p in chosen},"label":label,"all_plans":target=="all"}
        return self.group_picker(uid,self.wizard)

    def save_server_groups(self,uid,w,ids,server):
        if not ids or not set(ids).issubset({g["id"] for g in Panel(server).groups()}):
            raise Invalid("فهرست گروه‌ها تغییر کرده. دوباره تعویض گروه را باز کنید.")
        sid=w["sid"]
        with self.db:
            self.db.execute("BEGIN IMMEDIATE")
            if self.server_row(sid)["revision"]!=w["revision"]:
                raise Invalid("تنظیمات سرور تغییر کرده. دوباره تلاش کنید.")
            current={p["id"]:p["groups"] for p in self.q("SELECT id,groups FROM plans WHERE server=? AND active=1",(sid,))
                     if w["all_plans"] or p["id"] in w["editing"]}
            if current!=w["editing"]: raise Invalid("پلن‌ها تغییر کرده‌اند. دوباره تعویض گروه را باز کنید.")
            self.db.executemany("UPDATE plans SET groups=? WHERE id=? AND server=? AND active=1",
                                [(json.dumps(ids),pid,sid) for pid in current])
        return self.server_menu(sid,"✅ گروه‌های "+str(len(current))+" پلن برای تست‌های جدید ذخیره شد.\n\n")

    def group_picker(self,uid,w,refresh=False):
        groups=w["options"]; selected=w["selected"]; page=w["page"]; nonce=w["nonce"]
        pages=max(1,(len(groups)+9)//10)
        page=max(0,min(page,pages-1)); w["page"]=page
        prefix="a:g:"+nonce+":"
        rows=one([(("✅ " if g["id"] in selected else "⬜ ")+str(g["name"])[:55],prefix+"t:"+str(g["id"])) for g in groups[page*10:(page+1)*10]])
        nav=[]
        if page>0: nav.append(("◀️ قبلی",prefix+"p:"+str(page-1)))
        if page+1<pages: nav.append(("بعدی ▶️",prefix+"p:"+str(page+1)))
        if nav: rows.append(nav)
        rows.append([("✅ انتخاب همه",prefix+"all"),("❎ لغو انتخاب‌ها",prefix+"none")])
        rows+=one([("✅ تأیید و ادامه ("+str(len(selected))+")",prefix+"ok"),("🔙 بازگشت",prefix+"back")])
        body="🗂 انتخاب گروه‌های پاسارگارد\n\nروی گروه‌های موردنظر بزنید؛ انتخاب مجدد، تیک را حذف می‌کند.\nتعداد انتخاب‌شده: "+str(len(selected))+" از "+str(len(groups))+"\nصفحه "+str(page+1)+" از "+str(pages)
        if "editing" in w:
            rows[-2]=[("💾 ذخیره گروه‌ها ("+str(len(selected))+")",prefix+"ok")]
            body="🔄 "+w["label"]+"\nفقط برای تست‌های جدید\n"+body
        if any(g.get("simple") for g in groups): body+="\nگروه‌های دارای inbound فعال را انتخاب کنید."
        if refresh and w.get("message_id"):
            try:
                return self.tg("editMessageText",chat_id=uid,message_id=w["message_id"],text=body,reply_markup=kb(rows))
            except Fault as e:
                if e.not_modified: return {"message_id":w["message_id"]}
                if e.status!=400: raise
                self.menu_messages.pop(uid,None)
        msg=self.send(uid,body,rows)
        if isinstance(msg,dict): w["message_id"]=msg.get("message_id")
        return msg
    def group_callback(self,uid,a):
        w=self.wizard
        if not w or w.get("step")!="groups" or len(a)<4 or w.get("nonce")!=a[2]:
            raise Invalid("این منوی انتخاب گروه قدیمی است؛ دوباره وارد انتخاب گروه شوید.")
        server=self.server_row(w["sid"])
        if ("editing" not in w and not server["enabled"]) or server["revision"]!=w["revision"]:
            self.wizard=None
            raise Invalid("تنظیمات سرور تغییر کرده؛ دوباره وارد انتخاب گروه شوید.")
        action=a[3]
        allowed={g["id"] for g in w["options"]}
        if action=="t":
            gid=int(a[4])
            if gid not in allowed: raise Invalid("گروه معتبر نیست.")
            if gid in w["selected"]: w["selected"].remove(gid)
            else: w["selected"].add(gid)
        elif action=="p": w["page"]=int(a[4])
        elif action=="all": w["selected"]=set(allowed)
        elif action=="none": w["selected"].clear()
        elif action=="back":
            self.wizard=None
            if "editing" in w: return self.server_menu(w["sid"])
            return self.callback(uid,"a:addplan")
        elif action=="ok":
            if not w["selected"]: raise Invalid("حداقل یک گروه را انتخاب کنید.")
            ids=[g["id"] for g in w["options"] if g["id"] in w["selected"]]
            if "editing" in w: return self.save_server_groups(uid,w,ids,server)
            return self.ask("title","نام پلن تست را وارد کنید.",sid=w["sid"],groups=ids,revision=w["revision"])
        else: raise Invalid("گزینه معتبر نیست.")
        return self.group_picker(uid,w,refresh=True)
    def callback(self,uid,data):
        self.actor=uid
        if data=="home": self.wizard=None; return self.home(uid)
        if data.startswith("h:"): return self.home(uid,int(data.split(":")[1]))
        if data=="trial": return self.trial(uid)
        if data.startswith("claim:"): return self.claim(uid,int(data.split(":")[1]))
        if data.startswith("b:"):
            b=self.row("SELECT * FROM buttons WHERE id=?",(int(data.split(":")[1]),))
            if b: return self.send(uid,b["body"],one([("🔙 بازگشت","home")]))
            return self.home(uid)
        if not data.startswith("a:") or not self.is_admin(uid): return
        a=data.split(":"); action=a[1]
        if action=="g": return self.group_callback(uid,a)
        self.wizard=None
        if action=="home": return self.admin_home()
        if action=="reports": return self.reports_menu(uid)
        if action=="reporttest":
            self.write("INSERT INTO outbox(uid,body,kind) VALUES(?,?,'report')",(uid,"🔔 گزارش آزمایشی مدیر\nسامانه گزارش فعال است."))
            self.drain()
            return self.reports_menu(uid)
        if action=="reportretry":
            self.write("UPDATE outbox SET next=0 WHERE kind='report' AND uid=?",(uid,))
            self.drain()
            return self.reports_menu(uid)
        if action=="backup": return self.backup_menu()
        if action=="backupauto": return self.ask("backupauto","فاصله بکاپ خودکار به دقیقه؟ 120 یعنی هر دو ساعت؛ 0 برای غیرفعال کردن.")
        if action=="backupnow":
            self.send_document(uid,self.backup_bytes())
            return self.backup_menu()
        if action=="restore": return self.ask("restore","فایل بکاپ .raman را ارسال کنید. بازیابی بلافاصله انجام می‌شود و تنظیمات و کاربران محلی به زمان بکاپ بازمی‌گردند. اشتراک‌های روی پنل حذف یا بازگردانده نمی‌شوند.")
        if action=="welcome": return self.ask("welcome","متن جدید استارت را ارسال کنید.")
        if action=="quota_text": return self.ask("quota_text","متن فعلی اخطار اتمام سهمیه:\n"+self.get("quota_warning",DEFAULT_QUOTA_WARNING)+"\n\nمتن جدید را ارسال کنید (حداکثر ۲۰۰ واحد متنی تلگرام).")
        if action=="admins": return self.admin_menu(max(0,int(a[2])) if len(a)>2 else 0)
        if action=="addadmin": return self.ask("addadmin","آیدی عددی ادمین جدید را وارد کنید. تمام دسترسی‌ها از جمله دریافت بکاپ و افزودن ادمین به او داده می‌شود.")
        if action=="deladmin":
            target=int(a[2])
            if target==self.owner: raise Invalid("مدیر اصلی قابل حذف نیست.")
            return self.send(uid,"ادمین "+str(target)+" حذف شود؟",one([("✅ تأیید","a:confirmadmin:"+str(target)),("❌ لغو","a:admins")]))
        if action=="confirmadmin":
            target=int(a[2])
            if target==self.owner: raise Invalid("مدیر اصلی قابل حذف نیست.")
            with self.db:
                self.db.execute("DELETE FROM admins WHERE id=?",(target,))
                self.db.execute("DELETE FROM outbox WHERE uid=?",(target,))
            self.wizards.pop(target,None)
            if target==uid: return self.home(uid)
            return self.admin_menu()
        if action=="servers": return self.servers()
        if action=="plans": return self.plans()
        if action=="buttons": return self.buttons(int(a[2]) if len(a)>2 else 0)
        if action=="users": return self.users(int(a[2]))
        if action=="user": return self.user(int(a[2]))
        if action=="plan": return self.plan(int(a[2]))
        if action=="serverlist": return self.serverlist(int(a[2]) if len(a)>2 else 0)
        if action=="server": return self.server_menu(int(a[2]))
        if action=="sg":
            if len(a)==5 and a[3]=="page": return self.server_groups(uid,int(a[2]),page=int(a[4]))
            return self.server_groups(uid,int(a[2]),a[3] if len(a)>3 else None)
        if action=="serveredit":
            r=self.server_row(int(a[2]))
            field=a[3]
            prompts={"base":"IP و پورت جدید را بدون /dashboard وارد کنید. گروه‌های پنل جدید باید با پلن‌های فعلی سازگار باشند.","domain":"دامنه ساب را با پورت اختیاری وارد کنید. فقط اگر API لینک نسبی بدهد از آن استفاده می‌شود.","login":"نام کاربری جدید پنل را وارد کنید؛ سپس رمز حساب را وارد خواهید کرد.","password":"رمز عبور جدید پنل را وارد کنید."}
            if field not in prompts: raise Invalid("فیلد نامعتبر.")
            return self.ask("serveredit",prompts[field],sid=r["id"],revision=r["revision"],field=field)
        if action=="servertoggle":
            r=self.server_row(int(a[2]))
            if r["revision"]!=int(a[3]): raise Invalid("این منو قدیمی است؛ مجدداً وارد تنظیمات سرور شوید.")
            self.write("UPDATE servers SET enabled=1-enabled,revision=revision+1 WHERE id=?",(r["id"],))
            return self.server_menu(r["id"])
        if action=="serverdelete":
            r=self.server_row(int(a[2]))
            return self.send(uid,"سرور از ربات حذف می‌شود و پلن‌های آن دیگر نمایش داده نمی‌شوند. اشتراک‌های صادرشده در پاسارگارد حذف نمی‌شوند. مطمئن هستید؟",one([("✅ تأیید حذف","a:serverconfirm:"+str(r["id"])+":"+str(r["revision"])),("❌ لغو","a:server:"+str(r["id"]))]))
        if action=="serverconfirm":
            r=self.server_row(int(a[2]))
            if r["revision"]!=int(a[3]): raise Invalid("تنظیمات سرور تغییر کرده؛ دوباره تأیید کنید.")
            with self.db:
                self.db.execute("UPDATE servers SET deleted=1,enabled=0,login='',password='',tls_pin=NULL,revision=revision+1 WHERE id=?",(r["id"],))
                self.db.execute("UPDATE plans SET active=0 WHERE server=?",(r["id"],))
            self.send(uid,"✅ سرور از ربات حذف شد؛ اشتراک‌های قبلی دست‌نخورده هستند.")
            return self.serverlist()
        if action=="addserver": return self.ask("ip","IP و پورت سرور را وارد کنید؛ مثل 10.121.21.34:8000\n/dashboard را وارد نکنید. اتصال HTTP رمزنگاری ندارد؛ فقط شبکه مورد اعتماد.")
        if action=="addplan":
            rows=self.q("SELECT * FROM servers WHERE enabled=1 AND deleted=0 ORDER BY id")
            if not rows: raise Invalid("ابتدا یک سرور فعال ثبت کنید.")
            return self.send(uid,"سرور پلن را انتخاب کنید.",one([(r["base"],"a:choose:"+str(r["id"])) for r in rows]+[("🔙 بازگشت","a:servers")]))
        if action=="choose":
            sid=int(a[2]); r=self.server_row(sid)
            if not r["enabled"]: raise Invalid("سرور غیرفعال است.")
            groups=Panel(r).groups()
            if not groups: raise Invalid("هیچ گروه فعال دارای inbound در پنل یافت نشد.")
            options=list({g["id"]:g for g in groups}.values())
            self.wizard={"step":"groups","sid":sid,"revision":r["revision"],"options":options,"selected":set(),"page":0,"nonce":secrets.token_hex(5)}
            return self.group_picker(uid,self.wizard)
        if action=="edit":
            prompts={"title":"نام جدید پلن؟","bytes":"حجم جدید به گیگ؛ مثلاً 0.5 یا 500 MB","days":"مدت جدید به روز؟","cap":"محدودیت جدید هر کاربر؟"}
            return self.ask("edit",prompts[a[3]],pid=int(a[2]),field=a[3])
        if action=="delplan": return self.send(uid,"پلن حذف شود؟ اشتراک‌های صادرشده دست‌نخورده می‌مانند.",one([("✅ تأیید","a:confirmdel:"+a[2]),("❌ لغو","a:plans")]))
        if action=="confirmdel":
            self.write("UPDATE plans SET active=0 WHERE id=?",(int(a[2]),)); return self.plans()
        if action=="resetall": return self.send(uid,"با تأیید، تمامی کسانی که اشتراک تست گرفته‌اند مجدداً می‌توانند تست دریافت کنند. اشتراک‌های قبلی حذف نمی‌شوند.",one([("✅ تأیید ریست","a:confirmreset"),("❌ لغو","a:servers")]))
        if action=="confirmreset":
            self.write("UPDATE users SET epoch=epoch+1"); self.send(uid,"✅ سهمیه تمام کاربران ریست شد."); return self.servers()
        if action=="trialtitle": return self.ask("trial_title","نام جدید دکمه اشتراک تست را بفرستید.")
        if action=="buttonedit" and a[3] in ("title","body"):
            return self.ask("button_edit","نام جدید دکمه را بفرستید." if a[3]=="title" else "متن جدید دکمه را بفرستید.",field=a[3],bid=int(a[2]))
        if action=="addbutton": return self.ask("button_title","نام دکمه جدید را وارد کنید.")
        if action=="delbutton":
            self.write("DELETE FROM buttons WHERE id=?",(int(a[2]),)); return self.buttons()
        if action=="search": return self.ask("search","آیدی عددی کاربر را وارد کنید.")
        if action in ("block","unblock"):
            target=int(a[2])
            if action=="block" and self.is_admin(target): raise Invalid("ادمین قابل مسدودکردن نیست.")
            if not self.row("SELECT 1 FROM users WHERE id=?",(target,)): raise Invalid("کاربر پیدا نشد.")
            self.write("UPDATE users SET blocked=? WHERE id=?",(1 if action=="block" else 0,target))
            return self.user(target)
        if action=="resetuser":
            self.write("UPDATE users SET epoch=epoch+1 WHERE id=?",(int(a[2]),)); return self.user(int(a[2]))
        if action=="pm": return self.ask("pm","متن پیام خصوصی را وارد کنید.",target=int(a[2]))
        if action=="allow": return self.ask("allow","سقف اختصاصی هر پلن را وارد کنید؛ -1 نامحدود، 0 بازگشت به سقف پلن.",target=int(a[2]))
        if action=="broadcast": return self.ask("broadcast","متن پیام همگانی را وارد کنید.")
        if action=="confirmbroadcast": raise Invalid("برای تأیید، متن «ارسال» را در مرحله پیش‌نمایش بفرستید.")
    def message(self,uid,m):
        self.actor=uid
        text=m.get("text","").strip()
        if text=="/start" or text.startswith("/start "):
            # An explicit start is a new menu, not navigation in the old one.
            self.menu_messages.pop(uid,None)
            self.wizard=None
            if self.is_admin(uid):
                self.write("UPDATE outbox SET next=0 WHERE kind='report' AND uid=?",(uid,))
                self.drain()
            return self.home(uid)
        if text=="/cancel":
            self.wizard=None
            return self.home(uid)
        if not self.is_admin(uid) or not self.wizard: return self.home(uid)
        w=self.wizard; step=w["step"]
        if step=="restore":
            if not m.get("document"): raise Invalid("فایل بکاپ را به صورت فایل ارسال کنید.")
            self.restore_bytes(self.download_backup(m["document"]))
            self.send(uid,"✅ بکاپ با موفقیت بازیابی شد.")
            if self.is_admin(uid): return self.backup_menu()
            return self.home(uid)
        if not text: raise Invalid("لطفاً متن وارد کنید.")
        if step in ("quota_text","welcome","title","button_title","button_body","button_edit","trial_title","pm","broadcast") or (step=="edit" and w["field"]=="title"):
            visible=text
            text=marked_text(m)
        if step in ("trial_title","button_edit"):
            if step=="trial_title" or w["field"]=="title":
                if len(visible)>60: raise Invalid("نام حداکثر ۶۰ حرف.")
            if step=="trial_title": self.put("trial_title",text)
            elif w["field"]=="title": self.write("UPDATE buttons SET title=? WHERE id=?",(text,w["bid"]))
            else: self.write("UPDATE buttons SET body=? WHERE id=?",(text,w["bid"]))
            self.wizard=None
            return self.buttons()
        if step=="backupauto":
            n=number(text,0,525600)
            with self.db:
                self.db.executemany("INSERT OR REPLACE INTO kv(k,v) VALUES(?,?)",[("backup_minutes",str(n)),("backup_last",str(int(time.time()))),("backup_retry","0")])
            return self.backup_menu()
        if step=="quota_text":
            if len(visible.encode("utf-16-le"))//2>200: raise Invalid("متن اخطار برای پنجره تلگرام باید حداکثر ۲۰۰ واحد متنی باشد؛ متن کوتاه‌تری بفرستید.")
            self.put("quota_warning",text); self.wizard=None
            return self.buttons()
        if step=="welcome":
            if len(visible)>4000: raise Invalid("متن حداکثر ۴۰۰۰ حرف باشد.")
            self.put("welcome",text); self.wizard=None
            self.send(uid,"✅ متن استارت ذخیره شد.")
            return self.buttons()
        if step=="addadmin":
            target=number(text,1,2**63-1)
            if target==self.owner: raise Invalid("این آیدی مدیر اصلی است.")
            with self.db:
                self.db.execute("INSERT OR IGNORE INTO admins(id) VALUES(?)",(target,))
                self.db.execute("UPDATE users SET blocked=0 WHERE id=?",(target,))
            self.send(uid,"✅ ادمین اضافه شد. اگر هنوز ربات را استارت نکرده باید /start بزند.")
            return self.admin_menu()
        if step=="serveredit":
            r=self.server_row(w["sid"])
            if r["revision"]!=w["revision"]: raise Invalid("تنظیمات توسط ادمین دیگری تغییر کرده؛ دوباره وارد منو شوید.")
            field=w["field"]
            if field=="domain":
                self.write("UPDATE servers SET domain=?,revision=revision+1 WHERE id=?",(domain(text),r["id"]))
                return self.server_menu(r["id"])
            s={k:r[k] for k in ("base","domain","login","password","tls_pin")}
            s["edit_id"]=r["id"]; s["revision"]=r["revision"]
            if field=="base":
                if self.row("SELECT 1 FROM claims WHERE server=? AND status='pending' LIMIT 1",(r["id"],)):
                    raise Invalid("درخواست صدور نیمه‌تمام وجود دارد؛ قبل از تغییر IP آن را تعیین تکلیف کنید.")
                s["base"]=ip_base(text); s["tls_pin"]=None
            elif field=="login":
                s["login"]=text
                return self.ask("edit_password","رمز عبور حساب جدید را وارد کنید.",server=s)
            elif field=="password":
                self.ack.submit(self.delete_password_message,uid,m["message_id"])
                s["password"]=text
            else: raise Invalid("فیلد نامعتبر.")
            return self.start_edit_login(uid,s)
        if step=="edit_password":
            self.ack.submit(self.delete_password_message,uid,m["message_id"])
            return self.start_edit_login(uid,{**w["server"],"password":text})
        if step=="ip": return self.ask("domain","دامنه لینک ساب را بدون https:// وارد کنید؛ پورت اختیاری است. فقط برای لینک نسبی API استفاده می‌شود.",base=ip_base(text))
        if step=="domain": return self.ask("login","نام کاربری پنل را وارد کنید.",base=w["base"],domain=domain(text))
        if step=="login": return self.ask("password","رمز عبور پنل را وارد کنید. تلاش می‌شود پیام رمز حذف شود.",base=w["base"],domain=w["domain"],login=text)
        if step=="tls_confirm":
            supplied=text.lower().replace(":","").replace(" ","")
            if not secrets.compare_digest(supplied,w["pin"]): raise Invalid("اثر انگشت مطابقت ندارد؛ دوباره بررسی کنید یا لغو کنید.")
            s={**w["server"],"tls_pin":w["pin"]}
            if s.get("edit_id"): return self.start_edit_login(uid,s)
            # Return to password step on failed authentication; never persist the password until success.
            w={"step":"password","base":s["base"],"domain":s["domain"],"login":s["login"],"tls_pin":s["tls_pin"]}
            self.wizard=w
            self.pending_logins[uid]=(w,s,self.panel_workers.submit(self.login_panel,s))
            return self.send(uid,"🔄 در حال بررسی ورود امن به پنل...",one([("❌ لغو","a:home")]))
        if step=="password":
            self.ack.submit(self.delete_password_message,uid,m["message_id"])
            s={k:w[k] for k in ("base","domain","login")}; s["password"]=text
            if w.get("tls_pin"): s["tls_pin"]=w["tls_pin"]
            if uid in self.pending_logins:
                return self.send(uid,"بررسی قبلی هنوز در حال انجام است.")
            self.pending_logins[uid]=(w,s,self.panel_workers.submit(self.login_panel,s))
            return self.send(uid,"🔄 در حال بررسی اتصال به پنل...",one([("❌ لغو","a:home")]))
        if step=="groups":
            return self.send(uid,"گروه‌ها را از دکمه‌های شیشه‌ای انتخاب و سپس تأیید کنید.")
        if step=="title":
            if len(visible)>45: raise Invalid("نام حداکثر ۴۵ حرف.")
            return self.ask("bytes","حجم به گیگابایت؛ مثلاً 0.5 یا 500 MB برای ۵۰۰ مگابایت.",sid=w["sid"],groups=w["groups"],title=text,revision=w["revision"])
        if step=="bytes": return self.ask("days","چند روز اعتبار داشته باشد؟",sid=w["sid"],groups=w["groups"],title=w["title"],bytes=volume(text),revision=w["revision"])
        if step=="days": return self.ask("cap","هر کاربر چند بار بتواند این پلن را دریافت کند؟",sid=w["sid"],groups=w["groups"],title=w["title"],bytes=w["bytes"],days=number(text,1,3650),revision=w["revision"])
        if step=="cap":
            r=self.server_row(w["sid"])
            if not r["enabled"] or r["revision"]!=w["revision"]: raise Invalid("سرور یا تنظیمات آن تغییر کرده؛ پلن را از ابتدا اضافه کنید.")
            self.write("INSERT INTO plans(server,title,bytes,days,cap,groups) VALUES(?,?,?,?,?,?)",(w["sid"],w["title"],w["bytes"],w["days"],number(text),json.dumps(w["groups"])))
            self.wizard=None; self.send(uid,"✅ پلن ثبت شد."); return self.plans()
        if step=="edit":
            f=w["field"]
            if f=="title":
                if len(visible)>45: raise Invalid("نام حداکثر ۴۵ حرف.")
                value=text
            elif f=="bytes": value=volume(text)
            elif f=="days": value=number(text,1,3650)
            elif f=="cap": value=number(text)
            else: raise Invalid("فیلد نامعتبر.")
            self.write("UPDATE plans SET "+f+"=? WHERE id=? AND active=1",(value,w["pid"]))
            self.wizard=None; return self.plan(w["pid"])
        if step=="button_title":
            if len(visible)>60: raise Invalid("نام حداکثر ۶۰ حرف.")
            return self.ask("button_body","متنی که با لمس دکمه نمایش داده شود را وارد کنید.",title=text)
        if step=="button_body":
            self.write("INSERT INTO buttons(title,body) VALUES(?,?)",(w["title"],text)); self.wizard=None; return self.buttons()
        if step=="search": self.wizard=None; return self.user(number(text,1,2**63-1))
        if step=="allow":
            value=number(text,-1,1000000)
            self.write("UPDATE users SET allowance=? WHERE id=?",(value or None,w["target"])); self.wizard=None; return self.user(w["target"])
        if step=="pm":
            self.notify(w["target"],text); self.wizard=None; self.send(uid,"✅ پیام ارسال شد."); return self.user(w["target"])
        if step=="broadcast": return self.ask("broadcast_confirm","پیش‌نمایش:\n"+text+"\n\nبرای تأیید کلمه ارسال را بفرستید یا لغو کنید.",body=text)
        if step=="broadcast_confirm":
            if text!="ارسال": raise Invalid("برای تأیید دقیقاً «ارسال» را وارد کنید.")
            with self.db:
                cur=self.db.execute("INSERT INTO outbox(uid,body) SELECT id,? FROM users WHERE blocked=0 AND id<>? AND id NOT IN (SELECT id FROM admins)",(w["body"],self.owner))
            self.wizard=None; self.send(uid,"✅ "+str(cur.rowcount)+" پیام در صف ارسال قرار گرفت."); return self.admin_home()
    def handle(self,update):
        cb=update.get("callback_query"); m=(cb or {}).get("message") if cb else update.get("message")
        if not m or m.get("chat",{}).get("type")!="private": return
        u=cb["from"] if cb else m["from"]; uid=u["id"]
        if uid!=m["chat"]["id"]: return
        if cb and m.get("text") is not None and m.get("message_id"):
            self.menu_messages[uid]=m["message_id"]
        if not cb and (m.get("text","").strip()=="/start" or m.get("text","").strip().startswith("/start ")):
            self.menu_messages.pop(uid,None)
        with self.menu_context(uid,cb["id"] if cb else None):
            try:
                self.register(u)
                self.drain()
                if self.row("SELECT blocked FROM users WHERE id=?",(uid,))["blocked"] and not self.is_admin(uid):
                    if not self.answer_ui("دسترسی شما مسدود شده است.",True):
                        self.send(uid,"دسترسی شما مسدود شده است.")
                    return
                if cb:
                    if not cb.get("data","").startswith("claim:"): self.answer_ui()
                    self.callback(uid,cb.get("data",""))
                else: self.message(uid,m)
            except Invalid as e:
                if not self.answer_ui(str(e)[:200],True): self.send(uid,str(e))
            except Fault as e:
                self.answer_ui()
                self.send(uid,"خطای ارتباط: "+str(e)+"؛ دوباره تلاش کنید.")
            finally: self.answer_ui()
    def run(self):
        self.tg("deleteWebhook",drop_pending_updates=False)
        log.info("Bot started version %s (PID %s)",VERSION,os.getpid())
        # Written only after successful Telegram initialization.
        with open(__file__,"rb") as f: digest=hashlib.sha256(f.read()).hexdigest()
        ready=os.path.join(ROOT,"running.json")
        with open(ready+".tmp","w") as f: json.dump({"pid":os.getpid(),"version":VERSION,"sha256":digest},f)
        os.replace(ready+".tmp",ready)
        r=self.row("SELECT v FROM kv WHERE k='offset'"); offset=int(r["v"]) if r else 0
        while True:
            try:
                self.finish_logins()
                self.auto_backup()
                self.drain()
                queued=self.row("SELECT 1 FROM outbox WHERE next<=? LIMIT 1",(int(time.time()),))
                updates=self.tg("getUpdates",offset=offset,timeout=1 if queued or self.inflight or self.pending_logins else 20,allowed_updates=["message","callback_query"])
                for u in updates:
                    try: self.handle(u)
                    except Exception as e: log.warning("Update failed: %s",type(e).__name__)
                    offset=u["update_id"]+1
                    self.write("INSERT OR REPLACE INTO kv(k,v) VALUES('offset',?)",(str(offset),))
            except Exception as e:
                log.warning("Polling interrupted: %s",type(e).__name__); time.sleep(3)

def main():
    os.umask(0o077)
    with open(CONFIG) as f: cfg=json.load(f)
    if not re.fullmatch(r"\d+:[A-Za-z0-9_-]+",cfg["token"]) or int(cfg["admin_id"])<=0: raise SystemExit("Invalid config")
    os.makedirs(ROOT,mode=0o700,exist_ok=True)
    b=Bot(cfg,open_db(os.path.join(ROOT,"bot.sqlite3")))
    b.run()

if __name__=="__main__": main()
