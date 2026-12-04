import importlib.util, tempfile, pathlib, subprocess, unittest
spec=importlib.util.spec_from_file_location('updater',pathlib.Path(__file__).resolve().parents[1]/'scripts/update-bot-runtime.py')
u=importlib.util.module_from_spec(spec);spec.loader.exec_module(u)
class UpdaterTest(unittest.TestCase):
    def test_paths(self):
        for p in ['bot.php','delta_reseller_transfer.php','scripts/prepare-reseller-transfer.php','settings/reseller_template.sql','pay/index.php','deltapay/public/index.php','newmodule/feature.php']:
            self.assertTrue(u.allowed(p),p)
        for p in ['baseInfo.php','settings/npvs_creator_key.pem','settings/npv_public_keys/test.php','settings/temp.txt','tests/a.php','install/update.php','config.php.bak2','.git/config','vpsbot/bot.py','../a.php']:
            self.assertFalse(u.allowed(p),p)
    def test_selection(self):
        with tempfile.TemporaryDirectory() as d:
            root=pathlib.Path(d);s=root/'src';l=root/'live';s.mkdir();l.mkdir()
            subprocess.run(['git','init','-q',str(s)],check=True)
            for name in ['config.php','bot.php','new.php','baseInfo.php','logo.png','same.php']:
                (s/name).write_text('new')
            subprocess.run(['git','-C',str(s),'add','.'],check=True)
            for name in ['config.php','bot.php','baseInfo.php','logo.png']:(l/name).write_text('local')
            (l/'same.php').write_text('new')
            self.assertEqual(u.candidates(s,l),['new.php','config.php','bot.php'])
            (l/'new.php').symlink_to('/etc/passwd')
            with self.assertRaises(RuntimeError):u.candidates(s,l)
    def test_atomic_copy_permissions(self):
        import os,stat
        with tempfile.TemporaryDirectory() as d:
            root=pathlib.Path(d);s=root/'src';s.write_text('new')
            dst=root/'newdir'/'nested'/'a.php'
            old=os.umask(0o077)
            try:
                u.atomic_copy(s,dst,os.getuid(),os.getgid(),0o644)
                self.assertEqual(dst.read_text(),'new')
                self.assertEqual(stat.S_IMODE(dst.parent.stat().st_mode),0o755)
                self.assertEqual(stat.S_IMODE(dst.stat().st_mode),0o644)
            finally:os.umask(old)
    def test_worker_detection(self):
        live=pathlib.Path('/var/www/html/deltabotvps')
        self.assertEqual(u.worker_script('/usr/bin/php8.3',['php','-f','/var/www/html/deltabotvps/settings/warnusers.php'],'/root',live),'settings/warnusers.php')
        self.assertEqual(u.worker_script('/usr/bin/php',['php','rewardReport.php'],str(live/'settings'),live),'settings/rewardReport.php')
        self.assertEqual(u.worker_script('/usr/bin/php',['php','/var/www/html/deltabotvps/special_offer_invoice_expiry_worker.php','secret'],'/root',live),'special_offer_invoice_expiry_worker.php')
        self.assertIsNone(u.worker_script('/bin/bash',['bash','-c','php /var/www/html/deltabotvps/settings/warnusers.php'],'/root',live))
        self.assertIsNone(u.worker_script('/usr/bin/php',['php','/var/www/html/deltabotvps-other/worker.php'],'/root',live))
    def test_worker_drain(self):
        from unittest.mock import patch
        live=pathlib.Path('/var/www/html/deltabotvps')
        checks=iter([[(42,'settings/warnusers.php')],[]])
        with patch.object(u.time,'sleep'):
            self.assertTrue(u.wait_for_workers(live,5,lambda _:next(checks)))
        self.assertFalse(u.wait_for_workers(live,0,lambda _:[(42,'worker.php')]))
if __name__=='__main__':unittest.main()
