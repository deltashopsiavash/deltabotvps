<?php
if(PHP_SAPI !== 'cli' || !getenv('DELTA_CI_MYSQL_HOST')) exit(1);
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$connection = new mysqli(getenv('DELTA_CI_MYSQL_HOST'), getenv('DELTA_CI_MYSQL_USER'),
    getenv('DELTA_CI_MYSQL_PASSWORD'), getenv('DELTA_CI_MYSQL_DB'), (int)getenv('DELTA_CI_MYSQL_PORT'));
$connection->query("CREATE TEMPORARY TABLE setting(id INT AUTO_INCREMENT PRIMARY KEY, type VARCHAR(80), value TEXT)");
$connection->query("CREATE TEMPORARY TABLE users(userid BIGINT PRIMARY KEY, name TEXT, username TEXT,
    approval_inviter_input TEXT, approval_inviter_userid BIGINT, approval_inviter_username TEXT,
    approval_status VARCHAR(20), approval_updated_at BIGINT, approval_by BIGINT, step TEXT, temp TEXT) ENGINE=InnoDB");
$connection->query("INSERT INTO users(userid,approval_status) VALUES (1,'rejected'),(2,'rejected'),(3,'pending'),(4,'approved')");
$from_id = 7000000000;
$buttonValues = ['back_button'=>'Back'];
// Load only the named functions, without running the Telegram webhook.
foreach(['config.php'=>['getSettingValue','upsertSettingValue'], 'bot.php'=>['approvalGetManageListKeys','deltaApproveRejectedBatch']] as $file=>$names){
    $source = file_get_contents(__DIR__.'/../'.$file);
    foreach($names as $name){
        if(!preg_match('/^( *)function '. $name .'\\(.*?^\\1\\}/ms', $source, $match)) throw new Exception($name);
        eval($match[0]);
    }
}
function checkBatch($ok){ if(!$ok) throw new Exception('Approval assertion failed at '.debug_backtrace()[0]['line']); }
function rejectedCount(){
    global $connection;
    return (int)$connection->query("SELECT COUNT(*) FROM users WHERE approval_status='rejected'")->fetch_row()[0];
}
function nextToken($step='start', $token=''){
    $result = deltaApproveRejectedBatch($step, $token);
    return explode(':', $result[1]['inline_keyboard'][0][0]['callback_data'])[2] ?? '';
}
checkBatch(approvalGetManageListKeys('rejected')['inline_keyboard'][0][0]['callback_data']==='bulkApprove:start');
checkBatch(approvalGetManageListKeys('approved')['inline_keyboard'][0][0]['callback_data']!=='bulkApprove:start');
$first = nextToken();
checkBatch($first !== '');
nextToken('apply', $first);
$last = nextToken('confirm', $first);
checkBatch($last !== '' && rejectedCount()===2);
nextToken('cancel', $last);
nextToken('apply', $last);
checkBatch(rejectedCount()===2);
$last = nextToken('confirm', nextToken());
$connection->query("INSERT INTO users(userid,approval_status) VALUES (5,'rejected')");
nextToken('apply', $last);
checkBatch(rejectedCount()===3);
$last = nextToken('confirm', nextToken());
nextToken('apply', $last);
checkBatch(rejectedCount()===0);
checkBatch((int)$connection->query("SELECT COUNT(*) FROM users WHERE approval_by=7000000000 AND approval_status='approved'")->fetch_row()[0]===3);
checkBatch($connection->query("SELECT approval_status FROM users WHERE userid=3")->fetch_row()[0]==='pending');
$connection->query("UPDATE users SET approval_status='rejected' WHERE userid=1");
nextToken('apply', $last);
checkBatch(rejectedCount()===1);
echo "Bulk approval checks passed\n";
