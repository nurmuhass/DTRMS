<?php
declare(strict_types=1);

use Dtrms\Core\Database;
use Dtrms\Services\LocalDemoData;

if (PHP_SAPI!=='cli') {
    http_response_code(404);
    exit;
}
$config = require dirname(__DIR__) . '/bootstrap/app.php';
if (!LocalDemoData::allowed($config)) {
    fwrite(STDERR,"Reset is available only for dedicated local dtrms_test_demo_* schemas in development.\n");
    exit(2);
}
$db = Database::connect($config['database']);
$name = $config['database']['name'];
if ($db->query('SELECT DATABASE()')->fetchColumn()!==$name
    || (int)$db->query('SELECT @@port')->fetchColumn()!==(int)$config['database']['port']) {
    throw new RuntimeException('Unexpected reset database.');
}
try {
    if ($argc===1) {
        echo json_encode(['schema'=>$name,'proposed_clear'=>LocalDemoData::inventory($db)],JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR),PHP_EOL;
        exit;
    }
    $backupName = $argv[1];
    if ($argc!==3 || $argv[2]!=="RESET $name" || $backupName===$name
        || !preg_match('/\Adtrms_test_demo_backup_[a-z0-9_]+\z/',$backupName)) {
        throw new RuntimeException('Supply the restored backup schema and the exact phrase RESET followed by the active schema name.');
    }
    $backup = Database::connect(array_replace($config['database'],['name'=>$backupName]));
    echo json_encode(['schema'=>$name,'cleared'=>LocalDemoData::reset($db,$backup)],JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR),PHP_EOL;
} catch (RuntimeException $error) {
    fwrite(STDERR,$error->getMessage() . PHP_EOL);
    exit(3);
}
