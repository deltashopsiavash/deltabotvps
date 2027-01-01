import json
import pathlib
import tempfile
import unittest
from unittest.mock import patch
from raman_trial import bridge, reseller_trials as trials
from raman_trial import raman_core as core


def event(uid, cb, ident=1, owner=99):
    return {"op": "update", "owner": owner, "update": {"update_id": ident, "callback_query": {
        "id": str(ident), "from": {"id": uid}, "data": cb,
        "message": {"message_id": 45, "text": "old", "chat": {"id": uid, "type": "private"}}}}}


def child_event(uid,action,ident=1,rid=73,manager=False):
    return dict(event(uid,"rtc:"+action,ident),op="child_update",rid=rid,manager=manager)


class BridgeTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        path = pathlib.Path(self.tmp.name)
        self.db = core.open_db(str(path/"db.sqlite3"))
        self.bot = bridge.EmbeddedBot({"admin_id":99,"token":"123:abc"}, self.db, path/"view.json")
    def tearDown(self):
        for executor in (self.bot.delivery, self.bot.report_workers, self.bot.ack, self.bot.panel_workers):
            executor.shutdown(wait=True, cancel_futures=True)
        for child in self.bot.children.values():
            child.db.close()
        self.db.close()
        self.tmp.cleanup()

    def test_install_buttons(self):
        b = self.bot
        b.cfg["bot_url"] = "https://example.org/bot/"
        link = "https://example.org/sub/test"
        claim = {"remark":"12345", "payload":json.dumps({"data_limit":524288000,"expire":1800000000})}
        self.assertTrue(b.show_install_buttons())
        with self.assertRaises(core.Invalid):
            b.callback(101, "a:install:0")
        self.assertTrue(b.show_install_buttons())
        with patch.object(b,"send") as menu, patch.object(core,"qr_png",return_value=b"png"), patch.object(core.requests,"post") as post:
            post.return_value.__enter__.return_value.status_code = 200
            for value in ("0","0","1"):
                b.callback(99,"a:install:"+value)
                rows=menu.call_args.args[2]
                self.assertIn("a:install:"+("1" if value=="0" else "0"),[r[0][1] for r in rows])
                b.send_trial(100,claim,link)
                markup=json.loads(post.call_args.kwargs["data"]["reply_markup"])["inline_keyboard"]
                self.assertEqual(markup[0][0]["copy_text"]["text"],link)
                self.assertEqual([len(r) for r in markup],[1] if value=="0" else [1,2])
                self.assertFalse(b.enabled())

    def test_namespace_and_return(self):
        rows = core.kb([[("group","a:g:abc:t:5")], [("back","delta:main")], [("settings","delta:settings")]])
        result = bridge.prefixed_markup(rows)
        self.assertEqual([row[0]["callback_data"] for row in result["inline_keyboard"]], ["rt:a:g:abc:t:5", "mainMenu", "botSettings"])
        self.assertEqual(rows["inline_keyboard"][0][0]["callback_data"], "a:g:abc:t:5")
        copy = core.copy_markup("https://example.com/sub/abc")
        self.assertEqual(bridge.prefixed_markup(copy),copy)

    def test_default_off_and_toggle(self):
        self.assertFalse(self.bot.enabled())
        with patch.object(self.bot, "send"):
            with self.assertRaises(core.Invalid):
                self.bot.callback(100,"a:toggle")
            self.bot.callback(99,"a:toggle")
            self.assertTrue(self.bot.enabled())
            self.bot.callback(99,"a:toggle")
        self.assertFalse(json.loads(self.bot.state_path.read_text())["enabled"])
        with patch.object(self.bot,"claim") as claim, patch.object(self.bot,"send"), patch.object(self.bot,"answer_ui"):
            self.bot.callback(100,"claim:1")
            claim.assert_not_called()

    def test_owner_transfer_and_separate_admin(self):
        self.bot.write("INSERT INTO admins VALUES(101)")
        self.bot.sync_owner(102)
        self.assertTrue(self.bot.is_admin(102))
        self.assertTrue(self.bot.is_admin(101))
        self.assertFalse(self.bot.is_admin(99))
        self.assertEqual(json.loads(self.bot.state_path.read_text())["admins"],[101])

    def test_persistent_dedupe_and_scope(self):
        self.bot.toggle()
        ev=event(100,"rt:claim:1")
        self.assertTrue(bridge.validate(ev))
        with patch.object(self.bot,"handle") as handle, patch.object(self.bot,"acknowledge"):
            import copy
            self.bot.process(copy.deepcopy(ev))
            self.bot.process(copy.deepcopy(ev))
            handle.assert_called_once()
            self.assertEqual(handle.call_args.args[0]["callback_query"]["data"],"claim:1")
        self.assertFalse(bridge.validate(event(100,"buySubscription")))
        other=event(100,"rt:claim:1")
        other["update"]["callback_query"]["message"]["chat"]["id"]=102
        self.assertFalse(bridge.validate(other))

    def test_same_message_edit_and_back(self):
        self.bot.toggle()
        with patch.object(core.Bot,"tg",return_value={"message_id":45}) as tg, patch.object(self.bot,"drain"), patch.object(self.bot,"acknowledge"):
            self.bot.process(event(100,"rt:home"))
            edit=[c for c in tg.call_args_list if c.args[0]=="editMessageText"][0]
            self.assertEqual(edit.kwargs["message_id"],45)
            data=[x["callback_data"] for row in edit.kwargs["reply_markup"]["inline_keyboard"] for x in row]
            self.assertIn("rt:trial",data)
            self.assertIn("mainMenu",data)
            self.assertFalse(any(c.args[0]=="sendMessage" for c in tg.call_args_list))

    def test_restore_does_not_activate(self):
        self.bot.toggle()
        backup=self.bot.backup_bytes()
        self.bot.toggle()
        with patch.dict("os.environ",{"RAMAN_DATA":self.tmp.name}):
            self.bot.restore_bytes(backup)
        self.assertFalse(self.bot.enabled())
        self.assertTrue(self.bot.row("SELECT 1 FROM sqlite_master WHERE name='delta_raman_updates'"))

    def test_no_webhook_operations(self):
        for method in ("getUpdates","deleteWebhook","setWebhook"):
            with self.assertRaises(RuntimeError):
                self.bot.tg(method)

    def test_cancel_removes_menu_and_wizard(self):
        self.bot.actor=99
        self.bot.wizard={"step":"password"}
        self.bot.menu_messages[99]=45
        self.bot.process({"op":"cancel","uid":99})
        self.assertNotIn(99,self.bot.wizards)
        self.assertNotIn(99,self.bot.menu_messages)


    def seed(self):
        with self.db:
            self.db.execute("INSERT INTO servers(id,base,api,domain,login,password) VALUES(1,'http://10.1.1.1','http://10.1.1.1','example.org','a','b')")
            self.db.execute("INSERT INTO plans(server,title,bytes,days,cap,groups) VALUES(1,'TEST',500000000,1,1,'[1]')")

    def test_trial_quota_admin(self):
        b=self.bot
        with patch.object(trials,'directory',return_value={"id":73,"bot_username":"agent"}),patch.object(b,'send'):
            with self.assertRaises(core.Invalid): b.callback(17,'a:tq:count:73')
            b.callback(99,'a:tq:count:73')
            b.message(99,{'text':'۱۰۰'})
            self.assertEqual(trials.snapshot(self.db,73)['left'],100)
            b.callback(99,'a:tq:add:73')
            b.message(99,{'text':'10'})
            self.assertEqual(trials.snapshot(self.db,73)['left'],110)
            b.callback(99,'a:tq:volume:73')
            b.message(99,{'text':'500 MB'})
            self.assertEqual(trials.snapshot(self.db,73)['left'],524288000)
            self.assertEqual(trials.snapshot(self.db,74)['left'],0)
            b.callback(99,'a:tq:count:73')
            b.message(99,{'text':'/cancel'})
            self.assertIsNone(b.wizard)
            self.assertEqual(trials.snapshot(self.db,73)['unit'],'volume')

    def test_reseller_isolation_and_retries(self):
        self.seed()
        with self.assertRaises(core.Invalid):trials.reserve(self.db,74,7,1)
        trials.grant(self.db,73,'volume',trials.GIB,0)
        trials.grant(self.db,74,'count',1,0)
        ev=child_event(7,"claim:1",5)
        self.assertTrue(bridge.validate(ev))
        self.assertFalse(bridge.validate(dict(ev,update=event(7,'rt:a:home')['update'])))
        with patch.object(trials,'directory',return_value={"bot_token":"123:test","admin_userid":99}),patch.object(core.Panel,'provision',return_value='https://sub.example.org/sub/test') as provision,patch.object(core.Bot,'send_trial') as send,patch.object(core.Bot,'tg'),patch.object(core.Bot,'drain'):
            send.side_effect=core.Fault(502)
            self.bot.process(ev)
            self.assertEqual(trials.snapshot(self.db,73)['used'],0)
            self.assertEqual(trials.snapshot(self.db,73)['held'],0)
            send.side_effect=None
            self.bot.process(child_event(7,"claim:1",6))
            self.bot.process(child_event(7,"claim:1",6))
            self.bot.process(child_event(7,"claim:1",7))
            self.assertEqual(provision.call_count,1)
            self.assertEqual(send.call_count,2)
            self.assertEqual(trials.snapshot(self.db,73)['used'],524288000)
            self.bot.process(child_event(7,"claim:1",5,74))
            self.assertEqual(trials.snapshot(self.db,74)['left'],0)
            self.assertEqual(self.db.execute("SELECT COUNT(*) FROM claims").fetchone()[0],0)
            self.bot.process(child_event(8,"claim:1",8))
            self.assertEqual(trials.snapshot(self.db,73)['left'],24*trials.MIB)
            with self.assertRaises(core.Invalid):trials.reserve(self.db,73,9,1)
            trials.grant(self.db,73,'count',5,1)
            self.assertEqual(trials.snapshot(self.db,73)['left'],3)
            with self.assertRaises(core.Invalid):trials.grant(self.db,73,'count',6,1)
            self.assertEqual(trials.snapshot(self.db,74)['used'],1)

    def test_trial_disabled_and_definite_failure(self):
        self.seed()
        trials.grant(self.db,73,'count',1,0)
        with patch.object(core.Panel,'provision',side_effect=core.Fault(403)):
            with self.assertRaises(core.Fault):trials.issue(self.bot,self.bot,73,7,1)
        self.assertEqual(trials.snapshot(self.db,73)['left'],1)
        trials.grant(self.db,73,'count',0,1)
        with self.assertRaises(core.Invalid):trials.reserve(self.db,73,7,1)

    @patch.object(core.Bot,"drain")
    @patch.object(core.Bot,"tg",return_value={"message_id":45})
    @patch.object(trials,"directory",return_value={"bot_token":"777:agent","admin_userid":81})
    def test_child_settings_and_authority(self,directory,tg,drain):
        self.seed()
        self.bot.process(child_event(81,"a:home"))
        child=self.bot.children[73]
        buttons=[b["callback_data"] for c in tg.call_args_list if c.args[0]=="editMessageText"
                 for row in c.kwargs["reply_markup"]["inline_keyboard"] for b in row]
        self.assertIn("rtc:a:servers",buttons)
        self.assertIn("botSettings",buttons)
        self.assertNotIn("rtc:a:tq:list:0",buttons)
        self.bot.process(child_event(81,"a:install:0",2))
        self.assertFalse(child.show_install_buttons())
        self.assertTrue(self.bot.show_install_buttons())
        self.bot.process(child_event(7,"a:toggle",3))
        self.assertTrue(child.enabled())
        self.bot.process(child_event(81,"a:toggle",4))
        self.assertFalse(child.enabled())
        self.bot.process(child_event(81,"a:home",1,74))
        self.assertTrue(self.bot.children[74].enabled())
        self.bot.process(child_event(81,"a:tq:list:0",5))
        self.assertIsNone(self.bot.wizard)
        self.assertFalse(self.bot.enabled())
        trials.grant(self.db,73,'count',2,0)
        with patch.object(core.Panel,"provision") as panel:
            self.bot.process(child_event(7,"claim:1",6))
            panel.assert_not_called()
        self.assertEqual(trials.snapshot(self.db,73)["left"],2)
        self.bot.process(child_event(123,"a:toggle",7,manager=True))
        self.assertTrue(child.enabled())
        self.assertFalse(child.is_admin(123))
        self.bot.process(child_event(81,"a:welcome",8))
        msg={"message_id":56,"from":{"id":81},"chat":{"id":81,"type":"private"},"text":"سلام نماینده"}
        self.bot.process(dict(op="child_update",rid=73,manager=False,update={"update_id":9,"message":msg}))
        self.assertEqual(child.get("welcome"),msg["text"])
        self.assertNotEqual(self.bot.get("welcome"),msg["text"])
        self.assertNotEqual(self.bot.children[74].get("welcome"),msg["text"])

    @patch.object(core.Bot,"drain")
    @patch.object(core.Bot,"tg",return_value={"message_id":45})
    @patch.object(trials,"directory",return_value={"bot_token":"777:agent","admin_userid":81})
    def test_private_catalog_still_charges_parent_grant(self,directory,tg,drain):
        self.seed()
        self.bot.process(child_event(81,"a:home"))
        child=self.bot.children[73]
        child.write("INSERT INTO servers(id,base,api,domain,login,password) VALUES(1,'https://panel.example','https://panel.example','example.org','private','pass')")
        child.write("INSERT INTO plans(server,title,bytes,days,cap,groups) VALUES(1,'OWN',100000000,1,1,'[5]')")
        self.bot.process(child_event(81,"a:source:1",2))
        self.assertTrue(child.local_plans())
        with patch.object(core.Panel,"provision",return_value="https://sub.example.org/sub/test") as panel,patch.object(child,"send_trial"):
            self.bot.process(child_event(7,"claim:-1",3))
            panel.assert_not_called()
            trials.grant(self.db,73,"count",1,0)
            self.bot.process(child_event(7,"claim:1",4))
            panel.assert_not_called()
            self.bot.process(child_event(7,"claim:-1",5))
            self.assertEqual(panel.call_args.args[0]["group_ids"],[5])
            self.assertEqual(child.user_usage(7,0),1)
            self.bot.process(child_event(81,"a:resetuser:7",6))
            self.bot.process(child_event(7,"claim:-1",7))
            self.assertEqual(panel.call_count,1)
            self.assertEqual(trials.snapshot(self.db,73)["left"],0)
            self.assertEqual(self.bot.server_row(1)["login"],"a")

    @patch.object(trials,"directory",return_value={"bot_token":"777:agent","admin_userid":81})
    def test_child_backup_scope_and_restart(self,directory):
        child=bridge.load_child(self.bot,73)
        other=bridge.load_child(self.bot,74)
        child.put("welcome","first")
        child.put("backup_minutes","30")
        backup=child.backup_bytes()
        with self.assertRaises(core.Invalid):
            other.restore_bytes(backup)
        trials.grant(self.db,73,"count",4,0)
        child.put("welcome","changed")
        with patch.dict("os.environ",{"RAMAN_DATA":self.tmp.name}):
            child.restore_bytes(backup)
        self.assertEqual(child.get("welcome"),"first")
        self.assertEqual(trials.snapshot(self.db,73)["left"],4)
        child.put("backup_last",0)
        self.bot.children.pop(73).db.close()
        bridge.resume_children(self.bot)
        self.assertEqual(self.bot.children[73].get("welcome"),"first")

    def test_summary_receiver(self):
        import io
        from unittest.mock import Mock
        path=pathlib.Path(self.tmp.name)
        with patch.object(bridge,"DATA",path):
            testdb=core.open_db(str(path/"bot.sqlite3"))
            trials.init(testdb)
            trials.grant(testdb,73,"volume",trials.GIB,0)
            for rid in (73,74):
                receiver=object.__new__(bridge.Receiver)
                receiver.connection=Mock()
                receiver.rfile=io.BytesIO((json.dumps({"op":"child_summary","rid":rid})+"\n").encode())
                receiver.wfile=io.BytesIO()
                receiver.handle()
                response=json.loads(receiver.wfile.getvalue())
                self.assertEqual(response["visible"],rid==73)
                self.assertIn("باقی‌مانده",response["summary"])
                self.assertLess(len(receiver.wfile.getvalue()),1024)
            testdb.close()

    def test_worker_separates_reseller_from_mother(self):
        self.seed()
        trials.grant(self.db,73,"count",1,0)
        ev=child_event(99,"plans",5)
        with patch.object(trials,"directory",return_value={"bot_token":"1234:agent","admin_userid":99}),patch.object(core,"http",return_value={"ok":True,"result":{}}) as api:
            self.bot.process(ev)
            edit=next(c for c in api.call_args_list if "bot1234:agent/editMessageText" in c.args[0])
            markup=edit.args[2]["reply_markup"]["inline_keyboard"]
            self.assertEqual(markup[0][0]["callback_data"],"rtc:claim:1")
            self.assertEqual(self.bot.cfg["token"],"123:abc")
            self.assertEqual(self.bot.owner,99)
            self.assertIsNone(self.bot.wizard)

if __name__=="__main__":
    unittest.main()
