import json
import tempfile
import os
import unittest
from unittest.mock import patch
from datetime import datetime, timezone
from raman_trial import raman_core as bot

class TrialTests(unittest.TestCase):
    def setUp(self):
        self.tmp=tempfile.TemporaryDirectory()
        self.d=bot.open_db(self.tmp.name+"/test.sqlite3")
        with self.d:
            self.d.execute("INSERT INTO users(id) VALUES(100)")
            self.d.execute("INSERT INTO servers(id,base,api,domain,login,password) VALUES(1,'http://10.0.0.1:8000','http://10.0.0.1:8000','sub.example.org','admin','secret')")
            self.d.execute("INSERT INTO plans(server,title,bytes,days,cap,groups) VALUES(1,'Test',100000000,1,1,'[2]')")
    def tearDown(self):
        self.d.close()
        self.tmp.cleanup()
    def test_exact_volume(self):
        self.assertEqual(bot.volume("0.1"),100_000_000)
        self.assertEqual(bot.volume("0.2"),200_000_000)
        for v in ("0","NaN","-1","inf"):
            with self.assertRaises(bot.Invalid): bot.volume(v)
    def test_address(self):
        self.assertEqual(bot.ip_base("10.121.21.34:8000"),"http://10.121.21.34:8000")
        for v in ("10.0.0.1:8000/dashboard","999.0.0.1:8000","10.0.0.1:0"):
            with self.assertRaises(bot.Invalid): bot.ip_base(v)
        self.assertEqual(bot.sub_link("http://10.0.0.1:8000/sub/abc?q=x","sub.example.org"),"http://10.0.0.1:8000/sub/abc?q=x")
    def test_reserve_retry_limit_reset(self):
        a=bot.reserve(self.d,100,1)
        b=bot.reserve(self.d,100,1)
        self.assertEqual(a["remark"],b["remark"])
        with self.d: self.d.execute("UPDATE claims SET status='done',link='https://sub.example.org/sub/abc' WHERE id=?",(a["id"],))
        self.assertEqual(bot.reserve(self.d,100,1)["id"],a["id"])
        with self.d: self.d.execute("UPDATE users SET epoch=epoch+1 WHERE id=100")
        c=bot.reserve(self.d,100,1)
        self.assertNotEqual(c["id"],a["id"])
        self.assertEqual(json.loads(c["payload"])["data_limit"],104857600)
    def test_blocked(self):
        with self.d: self.d.execute("UPDATE users SET blocked=1 WHERE id=100")
        with self.assertRaises(bot.Invalid): bot.reserve(self.d,100,1)
    def test_api_creation(self):
        p=bot.Panel(self.d.execute("SELECT * FROM servers").fetchone())
        c=bot.reserve(self.d,100,1)
        body=json.loads(c["payload"])
        r={"username":body["username"],"data_limit":body["data_limit"],"expire":datetime.fromtimestamp(body["expire"],timezone.utc).isoformat(),"subscription_url":"/sub/test","note":body["note"]}
        with patch.object(p,"lookup",return_value=None),patch.object(p,"call",return_value=r) as call:
            self.assertEqual(p.provision(body),"https://sub.example.org/sub/test")
            call.assert_called_once_with("/api/user","POST",body)
        with patch.object(p,"lookup",return_value=r),patch.object(p,"call") as call:
            self.assertEqual(p.provision(body),"https://sub.example.org/sub/test")
            call.assert_not_called()
    def test_non_admin_no_management(self):
        b=bot.Bot({"admin_id":99,"token":"123:abc"},self.d)
        with patch.object(b,"send") as send:
            b.callback(100,"a:confirmreset")
            send.assert_not_called()
        self.assertEqual(self.d.execute("SELECT epoch FROM users WHERE id=100").fetchone()[0],0)

    def test_numeric_remark_and_collision(self):
        c=bot.reserve(self.d,100,1)
        self.assertRegex(c["remark"],r"^[1-9][0-9]{4}$")
        payload=json.loads(c["payload"])
        p=bot.Panel(self.d.execute("SELECT * FROM servers").fetchone())
        with patch.object(p,"lookup",return_value={"username":c["remark"],"note":"another user's account"}):
            with self.assertRaises(bot.RemarkConflict): p.provision(payload)
    def test_admin_wizards_and_reports(self):
        b=bot.Bot({"admin_id":99,"token":"123:abc"},self.d)
        with self.d: self.d.execute("INSERT INTO admins VALUES(101)")
        with patch.object(b,"send"):
            b.callback(99,"a:welcome")
            b.callback(101,"a:addadmin")
            b.message(99,{"text":"سلام جدید"})
            self.assertEqual(b.get("welcome"),"سلام جدید")
            b.message(101,{"text":"102"})
            self.assertTrue(b.is_admin(102))
            b.register({"id":103,"username":"example"})
            self.assertEqual({r[0] for r in self.d.execute("SELECT uid FROM outbox")},{99,101,102})
            b.callback(101,"a:confirmadmin:102")
            self.assertFalse(b.is_admin(102))
            with self.assertRaises(bot.Invalid): b.callback(101,"a:confirmadmin:99")
    def test_encrypted_restore(self):
        b=bot.Bot({"admin_id":99,"token":"123:abc"},self.d)
        b.put("welcome","old")
        b.put("offset","1")
        with self.d: self.d.execute("INSERT INTO admins VALUES(101)")
        backup=b.backup_bytes()
        self.assertNotIn(b"secret",backup)
        b.put("welcome","new")
        b.put("offset","5")
        with self.d: self.d.execute("DELETE FROM admins")
        with patch.dict(os.environ,{"RAMAN_DATA":self.tmp.name}):
            b.restore_bytes(backup)
        self.assertEqual(b.get("welcome"),"old")
        self.assertEqual(b.get("offset"),"5")
        self.assertTrue(b.is_admin(101))
        wrong=bot.Bot({"admin_id":99,"token":"123:other"},self.d)
        with self.assertRaises(bot.Invalid): wrong.restore_bytes(backup)
        with self.assertRaises(bot.Invalid): b.restore_bytes(backup[:-2]+b"xx")
    def test_auto_backup_schedule(self):
        b=bot.Bot({"admin_id":99,"token":"123:abc"},self.d)
        b.put("backup_minutes","120")
        b.put("backup_last","100")
        with patch("raman_trial.raman_core.time.time",return_value=7299),patch.object(b,"send_document") as send:
            b.auto_backup()
            send.assert_not_called()
        with patch("raman_trial.raman_core.time.time",return_value=7300),patch.object(b,"send_document") as send:
            b.auto_backup()
            send.assert_called_once()
            self.assertEqual(b.get("backup_last"),"7300")

    def test_panel_error_is_specific(self):
        import requests
        with patch.object(bot.requests.Session,"request",side_effect=requests.exceptions.ConnectTimeout()):
            with self.assertRaises(bot.Fault) as ctx:
                bot.http("http://10.0.0.1:8000/api/admin/token","POST",{"password":"secret"},True)
            self.assertIn("10.0.0.1:8000",str(ctx.exception))
            self.assertNotIn("secret",str(ctx.exception))
    def test_async_panel_completion(self):
        from concurrent.futures import Future
        b=bot.Bot({"admin_id":99,"token":"123:abc"},self.d)
        w={"step":"password"}
        b.wizards[99]=w
        f=Future()
        s={"base":"http://10.0.0.2:8000","domain":"example.org","login":"admin","password":"secret"}
        b.pending_logins[99]=(w,s,f)
        with patch.object(b,"send"):
            b.finish_logins()
            self.assertIn(99,b.pending_logins)
            f.set_result((s["base"],s["base"],None))
            b.finish_logins()
            self.assertNotIn(99,b.pending_logins)
            self.assertIsNotNone(b.row("SELECT * FROM servers WHERE base=?",(s["base"],)))

    def test_https_discovery_and_pin_confirmation(self):
        b=bot.Bot({"admin_id":99,"token":"123:abc"},self.d)
        s={"base":"http://10.0.0.2:8000","domain":"example.org","login":"admin","password":"secret"}
        https="https://10.0.0.2:8000"
        pin="ab"*32
        with patch.object(bot,"tls_probe",return_value=(https,pin)),patch.object(bot.Panel,"login") as login:
            with self.assertRaises(bot.PinRequired): b.login_panel(s)
            login.assert_not_called()
        with patch.object(bot.Panel,"login") as login:
            self.assertEqual(b.login_panel({**s,"tls_pin":pin}),(https,https,pin))
            login.assert_called_once()
        with patch.object(bot,"tls_probe",return_value=(https,None)),patch.object(bot.Panel,"login"):
            self.assertEqual(b.login_panel(s),(https,https,None))
    def test_pinned_connection_rejects_changed_cert_before_password(self):
        from unittest.mock import MagicMock
        conn=MagicMock()
        conn.sock.getpeercert.return_value=b"different certificate"
        with patch.object(bot.http_client,"HTTPSConnection",return_value=conn):
            with self.assertRaises(bot.Fault):
                bot.pinned_http("https://10.0.0.2:8000/api/admin/token","POST",{"password":"secret"},True,None,"ab"*32)
            conn.request.assert_not_called()
            conn.close.assert_called_once()
    def test_pinned_connection_accepts_matching_cert(self):
        from unittest.mock import MagicMock
        import hashlib
        conn=MagicMock()
        cert=b"certificate"
        conn.sock.getpeercert.return_value=cert
        conn.getresponse.return_value.status=200
        conn.getresponse.return_value.read.return_value=b'{"access_token":"fake"}'
        with patch.object(bot.http_client,"HTTPSConnection",return_value=conn):
            r=bot.pinned_http("https://10.0.0.2:8000/api/admin/token","POST",{"password":"secret"},True,None,hashlib.sha256(cert).hexdigest())
            self.assertEqual(r["access_token"],"fake")
            conn.request.assert_called_once()

    def test_group_permission_fallback(self):
        p=bot.Panel(self.d.execute("SELECT * FROM servers").fetchone())
        with patch.object(p,"call",side_effect=[bot.Fault(403),{"groups":[{"id":2,"name":"allowed"}],"total":1}]) as call:
            self.assertEqual(p.groups(),[{"id":2,"name":"allowed","simple":True}])
            self.assertIn("/api/groups/simple?",call.call_args.args[0])
        with patch.object(p,"call",side_effect=bot.Fault(403)):
            with self.assertRaisesRegex(bot.Invalid,"groups.read"): p.groups()
    def test_server_disable_enable_delete(self):
        b=bot.Bot({"admin_id":99,"token":"123:abc"},self.d)
        c=bot.reserve(self.d,100,1)
        with self.d: self.d.execute("UPDATE claims SET status='done',link='https://sub.example.org/test' WHERE id=?",(c["id"],))
        with patch.object(b,"send"):
            b.callback(99,"a:servertoggle:1:0")
            with self.assertRaises(bot.Invalid): bot.reserve(self.d,100,1)
            b.callback(99,"a:servertoggle:1:1")
            self.assertEqual(bot.reserve(self.d,100,1)["id"],c["id"])
            b.callback(99,"a:serverconfirm:1:2")
            self.assertEqual(b.row("SELECT deleted FROM servers WHERE id=1")[0],1)
            self.assertEqual(b.row("SELECT password FROM servers WHERE id=1")[0],"")
            self.assertEqual(b.row("SELECT status FROM claims WHERE id=?",(c["id"],))[0],"done")
            self.assertEqual(b.row("SELECT active FROM plans WHERE id=1")[0],0)
            with self.assertRaises(bot.Invalid): bot.reserve(self.d,100,1)
    def test_server_edit_domain_and_validated_login(self):
        from concurrent.futures import Future
        b=bot.Bot({"admin_id":99,"token":"123:abc"},self.d)
        with patch.object(b,"send"):
            b.callback(99,"a:serveredit:1:domain")
            b.message(99,{"text":"new.example.org"})
            self.assertEqual(b.server_row(1)["domain"],"new.example.org")
            r=b.server_row(1)
            s={k:r[k] for k in ("base","domain","login","password","tls_pin")}
            s.update(edit_id=1,revision=r["revision"],password="newpassword")
            w={"step":"edit_password","server":s}
            b.wizards[99]=w
            f=Future()
            b.pending_logins[99]=(w,s,f)
            f.set_exception(bot.Fault(403))
            b.finish_logins()
            self.assertEqual(b.server_row(1)["password"],"secret")
            f=Future()
            b.pending_logins[99]=(w,s,f)
            f.set_result((s["base"],s["base"],None))
            b.finish_logins()
            self.assertEqual(b.server_row(1)["password"],"newpassword")
            self.assertEqual(b.row("SELECT server FROM plans WHERE id=1")[0],1)

    def test_group_picker_multiselect_and_page(self):
        b=bot.Bot({"admin_id":99,"token":"123:abc"},self.d)
        groups=[{"id":i,"name":"Group "+str(i)} for i in range(1,13)]
        with patch.object(bot.Panel,"groups",return_value=groups),patch.object(b,"send",return_value={"message_id":50}) as send,patch.object(b,"tg") as tg:
            b.callback(99,"a:choose:1")
            w=b.wizards[99]; prefix="a:g:"+w["nonce"]+":"
            self.assertEqual(w["selected"],set())
            self.assertIn("Group 1",send.call_args.args[2][0][0][0])
            b.callback(99,prefix+"t:2")
            b.callback(99,prefix+"p:1")
            b.callback(99,prefix+"t:12")
            self.assertEqual(w["selected"],{2,12})
            self.assertEqual(w["page"],1)
            b.callback(99,prefix+"t:12")
            self.assertEqual(w["selected"],{2})
            b.callback(99,prefix+"all")
            self.assertEqual(len(w["selected"]),12)
            b.callback(99,prefix+"none")
            with self.assertRaises(bot.Invalid): b.callback(99,prefix+"ok")
            b.callback(99,prefix+"t:12")
            b.callback(99,prefix+"ok")
            self.assertEqual(b.wizards[99]["step"],"title")
            self.assertEqual(b.wizards[99]["groups"],[12])
            with self.assertRaises(bot.Invalid): b.callback(99,prefix+"t:2")
    def test_group_picker_permission_and_stale_server(self):
        b=bot.Bot({"admin_id":99,"token":"123:abc"},self.d)
        with patch.object(bot.Panel,"groups",return_value=[{"id":2,"name":"Allowed"}]),patch.object(b,"send",return_value={"message_id":50}):
            b.callback(99,"a:choose:1")
            w=b.wizards[99]; prefix="a:g:"+w["nonce"]+":"
            b.callback(100,prefix+"t:2")
            self.assertEqual(w["selected"],set())
            with self.assertRaises(bot.Invalid): b.callback(99,prefix+"t:3")
            with self.d: self.d.execute("UPDATE servers SET revision=revision+1 WHERE id=1")
            with self.assertRaises(bot.Invalid): b.callback(99,prefix+"t:2")

    def test_exact_absolute_subscription_link_and_qr(self):
        from unittest.mock import MagicMock
        link="https://sub.example.org:8000/sub/signed.token?q=x%2Fy&v=1"
        self.assertEqual(bot.sub_link(link,"override.example.org"),link)
        self.assertEqual(bot.sub_link("/sub/signed.token?q=x%2Fy&v=1","sub.example.org"),"https://sub.example.org/sub/signed.token?q=x%2Fy&v=1")
        self.assertEqual(bot.domain("sub.example.org:8000"),"sub.example.org:8000")
        self.assertEqual(bot.sub_link("/sub/test","sub.example.org:8000"),"https://sub.example.org:8000/sub/test")
        self.assertEqual(bot.copy_markup(link)["inline_keyboard"][0][0]["copy_text"]["text"],link)
        self.assertIsNone(bot.copy_markup("x"*257))
        self.assertTrue(bot.qr_png(link).startswith(b"\x89PNG\r\n\x1a\n"))
        b=bot.Bot({"admin_id":99,"token":"123:abc"},self.d)
        c=bot.reserve(self.d,100,1)
        res=MagicMock()
        res.__enter__.return_value.status_code=200
        res.__enter__.return_value.json.return_value={"ok":True}
        with patch.object(bot.requests,"post",return_value=res) as post,patch.object(bot,"qr_png",wraps=bot.qr_png) as qr:
            b.send_trial(100,c,link)
            qr.assert_called_once_with(link)
            data=post.call_args.kwargs["data"]
            self.assertIn(bot.html.escape(link),data["caption"])
            self.assertEqual(json.loads(data["reply_markup"])["inline_keyboard"][0][0]["copy_text"]["text"],link)
    def test_exhausted_quota_never_redelivers(self):
        b=bot.Bot({"admin_id":99,"token":"123:abc"},self.d)
        c=bot.reserve(self.d,100,1)
        with self.d: self.d.execute("UPDATE claims SET status='done',link='https://sub.example.org/sub/old' WHERE id=?",(c["id"],))
        with patch.object(bot.Panel,"lookup") as lookup,patch.object(bot.Panel,"provision") as provision,patch.object(b,"send_trial") as send,patch.object(b,"tg") as tg:
            with b.menu_context(100,"callback123"):
                b.claim(100,1)
            tg.assert_called_once_with("answerCallbackQuery",callback_query_id="callback123",text=bot.DEFAULT_QUOTA_WARNING,show_alert=True,cache_time=0)
            lookup.assert_not_called()
            provision.assert_not_called()
            send.assert_not_called()
            self.assertEqual(self.d.execute("SELECT count(*) FROM claims").fetchone()[0],1)
            self.assertEqual(b.row("SELECT link_verified FROM claims WHERE id=?",(c["id"],))[0],0)

    def test_qr_failure_keeps_copyable_text(self):
        b=bot.Bot({"admin_id":99,"token":"123:abc"},self.d)
        c=bot.reserve(self.d,100,1)
        link="https://sub.example.org:8000/sub/test"
        with patch.object(bot.requests,"post",side_effect=bot.requests.exceptions.ConnectTimeout()),patch.object(b,"tg") as tg:
            b.send_trial(100,c,link)
            self.assertEqual(tg.call_args.args[0],"sendMessage")
            self.assertEqual(tg.call_args.kwargs["reply_markup"]["inline_keyboard"][0][0]["copy_text"]["text"],link)

    def test_reports_to_every_admin_and_retry(self):
        from concurrent.futures import Future
        b=bot.Bot({"admin_id":99,"token":"123:abc"},self.d)
        with self.d: self.d.execute("INSERT INTO admins VALUES(101)")
        with self.d: b.report("test report")
        b.queue(100,"broadcast")
        failed=Future(); failed.set_exception(bot.Fault(403))
        passed=Future(); passed.set_result({"message_id":50})
        broadcast=Future()
        with patch.object(b.report_workers,"submit",side_effect=[failed,passed]) as report_submit,patch.object(b.delivery,"submit",return_value=broadcast):
            b.drain()
            self.assertEqual(report_submit.call_count,2)
            self.assertEqual(len(b.inflight),3)
            b.drain()
            self.assertEqual(b.row("SELECT last_error FROM outbox WHERE uid=99")[0],"HTTP 403")
            self.assertEqual(b.row("SELECT attempts FROM outbox WHERE uid=99")[0],1)
            self.assertIsNone(b.row("SELECT id FROM outbox WHERE uid=101"))
            self.assertEqual(b.get("report_error:99"),"HTTP 403")
            self.assertTrue(b.get("report_last:101"))
        with patch.object(b,"send"),patch.object(b,"drain"):
            b.callback(99,"a:reportretry")
            self.assertEqual(b.row("SELECT next FROM outbox WHERE uid=99")[0],0)
            b.callback(99,"a:reporttest")
            self.assertEqual(b.row("SELECT count(*) FROM outbox WHERE uid=99")[0],2)
    def test_new_trial_report_committed_before_delivery(self):
        b=bot.Bot({"admin_id":99,"token":"123:abc"},self.d)
        with self.d: self.d.execute("INSERT INTO admins VALUES(101)")
        link="https://sub.example.org:8000/sub/test"
        with patch.object(bot.Panel,"provision",return_value=link),patch.object(b,"send_trial"),patch.object(b,"drain"),patch.object(b,"quota_warning"):
            b.claim(100,1)
            rows=self.d.execute("SELECT uid,kind,body FROM outbox ORDER BY uid").fetchall()
            self.assertEqual([r["uid"] for r in rows],[99,101])
            self.assertTrue(all(r["kind"]=="report" and "اشتراک تست جدید" in r["body"] for r in rows))
            b.claim(100,1)
            self.assertEqual(self.d.execute("SELECT count(*) FROM outbox").fetchone()[0],2)

    def test_menu_edits_in_place_and_notifications_stay_separate(self):
        b=bot.Bot({"admin_id":99,"token":"123:abc"},self.d)
        with patch.object(b,"tg",return_value={"message_id":50}) as tg:
            with b.menu_context(99):
                b.home(99)
                b.admin_home()
                b.servers()
                b.notify(99,"report")
            self.assertEqual([x.args[0] for x in tg.call_args_list],["sendMessage","editMessageText","editMessageText","sendMessage"])
            self.assertEqual(tg.call_args_list[1].kwargs["message_id"],50)
            self.assertEqual(tg.call_args_list[2].kwargs["message_id"],50)
            with b.menu_context(99):
                tg.side_effect=bot.Fault(400,not_modified=True)
                b.home(99)
                self.assertEqual(tg.call_args.args[0],"editMessageText")
    def test_expired_menu_fallback_and_callback_uses_clicked_message(self):
        b=bot.Bot({"admin_id":99,"token":"123:abc"},self.d)
        b.menu_messages[99]=40
        with patch.object(b,"tg",side_effect=[bot.Fault(400),{"message_id":51}]) as tg:
            with b.menu_context(99):
                b.home(99)
            self.assertEqual(b.menu_messages[99],51)
            self.assertEqual([x.args[0] for x in tg.call_args_list],["editMessageText","sendMessage"])
        with patch.object(b,"tg",return_value={"message_id":55}) as tg,patch.object(b,"drain"),patch.object(b.ack,"submit"):
            b.handle({"callback_query":{"id":"cb","from":{"id":99},"data":"a:home","message":{"message_id":55,"text":"old menu","chat":{"id":99,"type":"private"}}}})
            self.assertEqual(tg.call_args.args[0],"editMessageText")
            self.assertEqual(tg.call_args.kwargs["message_id"],55)
    def test_explicit_block_unblock_and_emoji(self):
        b=bot.Bot({"admin_id":99,"token":"123:abc"},self.d)
        with patch.object(b,"send") as send:
            b.callback(99,"a:block:100")
            b.callback(99,"a:block:100")
            self.assertEqual(b.row("SELECT blocked FROM users WHERE id=100")[0],1)
            self.assertIn("آنبلاک",send.call_args.args[2][0][0][0])
            b.callback(99,"a:unblock:100")
            b.callback(99,"a:unblock:100")
            self.assertEqual(b.row("SELECT blocked FROM users WHERE id=100")[0],0)
            self.assertIn("بلاک کاربر",send.call_args.args[2][0][0][0])
        self.assertEqual(bot.button_label("پلن تست","claim:1"),"📦 پلن تست")
        self.assertEqual(bot.button_label("🎁 تست","trial"),"🎁 تست")
    def test_custom_quota_text(self):
        b=bot.Bot({"admin_id":99,"token":"123:abc"},self.d)
        with patch.object(b,"send"),patch.object(b,"tg") as tg:
            b.callback(99,"a:quota_text")
            b.message(99,{"text":"⚠️ سهمیه تست تمام شد."})
            self.assertEqual(b.get("quota_warning"),"⚠️ سهمیه تست تمام شد.")
            with b.menu_context(100,"cb"):
                b.quota_warning(100)
            tg.assert_called_once_with("answerCallbackQuery",callback_query_id="cb",text="⚠️ سهمیه تست تمام شد.",show_alert=True,cache_time=0)
            b.callback(99,"a:quota_text")
            with self.assertRaises(bot.Invalid): b.message(99,{"text":"x"*201})
            self.assertEqual(b.get("quota_warning"),"⚠️ سهمیه تست تمام شد.")

    def test_explicit_start_creates_new_menu_and_callbacks_edit_it(self):
        b=bot.Bot({"admin_id":99,"token":"123:abc"},self.d)
        b.menu_messages[99]=40
        with patch.object(b,"tg",side_effect=[{"message_id":51},{"message_id":52},{"message_id":52}]) as tg,patch.object(b,"drain"),patch.object(b.ack,"submit"):
            for i,text in enumerate(("/start","/start payload")):
                b.handle({"message":{"message_id":60+i,"from":{"id":99},"text":text,"chat":{"id":99,"type":"private"}}})
            self.assertEqual(b.menu_messages[99],52)
            b.handle({"callback_query":{"id":"cb","from":{"id":99},"data":"a:home","message":{"message_id":52,"text":"menu","chat":{"id":99,"type":"private"}}}})
            self.assertEqual([x.args[0] for x in tg.call_args_list],["sendMessage","sendMessage","editMessageText"])
            self.assertEqual(tg.call_args.kwargs["message_id"],52)

    def test_trial_presentation(self):
        link="https://example.org:8000/sub/test?q=a%2Fb&x=3"
        rows=bot.copy_markup(link,"https://bot.example.org/deltabotvps/")["inline_keyboard"]
        self.assertEqual([len(row) for row in rows],[1,2])
        for item,app in zip(rows[1],["ng","box"]):
            url,token=item["url"].split("#"+app+":")
            self.assertEqual(url,"https://bot.example.org/deltabotvps/trial-install.html")
            self.assertEqual(bot.base64.urlsafe_b64decode(token+"==").decode(),link)
        self.assertEqual(bot.iran_time(datetime(2026,12,30,10,37,tzinfo=timezone.utc).timestamp()),"۱۴۰۵/۱۰/۰۹، ۱۴:۰۷")
        self.assertEqual(bot.iran_time(datetime(2026,3,20,20,30,tzinfo=timezone.utc).timestamp()),"۱۴۰۵/۰۱/۰۱، ۰۰:۰۰")
        with self.d: self.d.execute("UPDATE plans SET bytes=500000000")
        payload=json.loads(bot.reserve(self.d,100,1)["payload"])
        self.assertEqual(payload["data_limit"],524288000)
        self.assertEqual(bot.panel_size(payload["data_limit"]),"500 مگابایت")
        self.assertEqual(bot.panel_bytes(bot.volume("0.5")),524288000)
        self.assertEqual(bot.panel_bytes(bot.volume("500 MB")),524288000)
        self.assertEqual(bot.panel_bytes(bot.volume("1")),1073741824)

    def test_premium_edit(self):
        b=bot.Bot({"admin_id":99,"token":"123:abc"},self.d)
        message={"text":"  😀 🌟 تست 🌟","entities":[dict(type="custom_emoji",offset=n,length=2,custom_emoji_id=str(n)) for n in (5,12)]}
        with patch.object(bot,"http",return_value={"ok":True,"result":{}}) as api:
            b.callback(99,"a:welcome")
            b.message(99,message)
            b.home(100)
            sent=api.call_args.args[2]
            self.assertEqual(sent["text"],message["text"].strip())
            self.assertEqual([e["offset"] for e in sent["entities"]],[3,10])
            b.callback(99,"a:addbutton")
            b.message(99,message)
            b.message(99,message)
            b.home(100)
            keys=api.call_args.args[2]["reply_markup"]["inline_keyboard"]
            self.assertTrue(any(x.get("icon_custom_emoji_id")=="5" for row in keys for x in row))
            b.callback(100,"b:1")
            self.assertEqual(api.call_args.args[2]["entities"],sent["entities"])
            b.callback(99,"a:edit:1:title")
            b.message(99,message)
            b.trial(100)
            self.assertEqual(api.call_args.args[2]["reply_markup"]["inline_keyboard"][0][0]["icon_custom_emoji_id"],"5")

if __name__=="__main__": unittest.main()
