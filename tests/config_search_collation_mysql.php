<?php
// Execute the actual search/list SQL from source, against a mixed-collation fixture.
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$db=new mysqli(getenv('DELTA_CI_MYSQL_HOST')?:'127.0.0.1',getenv('DELTA_CI_MYSQL_USER')?:'root',getenv('DELTA_CI_MYSQL_PASSWORD')?:'',getenv('DELTA_CI_MYSQL_DB')?:'',(int)(getenv('DELTA_CI_MYSQL_PORT')?:3306));
$db->set_charset('utf8mb4');
$db->query("SET collation_connection='utf8mb4_general_ci'");
$db->query("CREATE TEMPORARY TABLE orders_list (id INT PRIMARY KEY, userid VARCHAR(30), server_id INT, remark VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_persian_ci, delta_display_name VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci, amount INT, date VARCHAR(30), status INT, agent_bought INT)");
$db->query("CREATE TEMPORARY TABLE server_info (id INT PRIMARY KEY,title VARCHAR(100))");
$db->query("INSERT INTO server_info VALUES (1,'test')");
$db->query("INSERT INTO orders_list VALUES (1,'123',1,'p1p-45623','نام آزمایشی',100,'1',1,0),(2,'123',1,'old-2',NULL,100,'1',1,0),(3,'999',1,'other','نام آزمایشی',100,'1',1,0)");
function findSQL($file,$needle){
    foreach(file(dirname(__DIR__).'/'.$file) as $line){
        if(strpos($line,$needle)!==false && preg_match('/prepare\("([^"]+)"\)/',$line,$m))return $m[1];
    }
    throw new RuntimeException('Missing source query');
}
function countResult($db,$sql,$types,$args,$expected,$name=null){
    $st=$db->prepare($sql);$st->bind_param($types,...$args);$st->execute();$res=$st->get_result();
    if($res->num_rows!==$expected)throw new RuntimeException('Wrong row count');
    if($name!==null&&$res->fetch_assoc()['remark']!==$name)throw new RuntimeException('Wrong display name');
    $st->close();
}
$admin=findSQL('bot.php','o.`delta_display_name`');
countResult($db,$admin,'s',['p1p-45623'],1,'نام آزمایشی');
countResult($db,$admin,'s',['نام آزمایشی'],2);
countResult($db,$admin,'s',['old-2'],1,'old-2');
$list=null;
foreach(file(dirname(__DIR__).'/config.php') as $line){
    if(strpos($line,'delta_display_name')!==false && strpos($line,'LIMIT ? OFFSET ?')!==false && preg_match('/prepare\("([^"]+)"\)/',$line,$m)){$list=$m[1];break;}
}
countResult($db,$list,'iii',[123,8,0],2);
$search=findSQL('config.php','CONCAT_WS(\' \',CONVERT(`remark`');
countResult($db,$search,'isi',[123,'نام آزمایشی',20],1,'نام آزمایشی');
echo "DELTA_CONFIG_SEARCH_MIXED_COLLATION_OK\n";
