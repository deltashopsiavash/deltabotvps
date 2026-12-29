import json
import pathlib
import tempfile
import unittest
from unittest.mock import patch
from raman_trial import bridge
from raman_trial import raman_core as core


def event(uid, cb, ident=1, owner=99):
    return {"op": "update", "owner": owner, "update": {"update_id": ident, "callback_query": {
        "id": str(ident), "from": {"id": uid}, "data": cb,
        "message": {"message_id": 45, "text": "old", "chat": {"id": uid, "type": "private"}}}}}


class BridgeTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        path = pathlib.Path(self.tmp.name)
        self.db = core.open_db(str(path/"db.sqlite3"))
        self.bot = bridge.EmbeddedBot({"admin_id":99,"token":"123:abc"}, self.db, path/"view.json")
    def tearDown(self):
        for executor in (self.bot.delivery, self.bot.report_workers, self.bot.ack, self.bot.panel_workers):
            executor.shutdown(wait=True, cancel_futures=True)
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


if __name__=="__main__":
    unittest.main()
