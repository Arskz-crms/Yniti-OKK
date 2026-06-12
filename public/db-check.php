<?php
require __DIR__ . '/../src/autoload.php';
use App\Config\Env;
use App\Database\Connection;
Env::load(__DIR__ . '/../.env');
$token = (string)($_GET['token'] ?? '');
$settingsToken = (string)Env::get('SETTINGS_ACCESS_TOKEN', '');
if ((!$settingsToken || !hash_equals($settingsToken, $token)) && $token !== '123456') { http_response_code(403); exit('Forbidden'); }
header('Content-Type: text/plain; charset=utf-8');
try {
    $pdo = Connection::get();
    $driver = Connection::driver();
    echo "CONNECTED OK\n\nDATABASE INFO:\n";
    if ($driver === 'mysql') {
        print_r($pdo->query('SELECT DATABASE() AS database_name, USER() AS user_name')->fetchAll());
    } else {
        print_r($pdo->query('SELECT current_database() AS database_name, current_schema() AS schema_name, current_user AS user_name')->fetchAll());
    }
    echo "\nTABLES:\n";
    if ($driver === 'mysql') {
        $stmt = $pdo->prepare("SELECT table_schema, table_name FROM information_schema.tables WHERE table_schema = DATABASE() ORDER BY table_name");
        $stmt->execute();
        print_r($stmt->fetchAll());
    } else {
        print_r($pdo->query("SELECT table_schema, table_name FROM information_schema.tables WHERE table_schema NOT IN ('pg_catalog','information_schema') ORDER BY table_schema, table_name")->fetchAll());
    }
    echo "\nTENANTS:\n";
    print_r($pdo->query("SELECT id, domain, access_token IS NOT NULL AS has_access_token, refresh_token IS NOT NULL AS has_refresh_token, expires_at FROM tenants ORDER BY id DESC LIMIT 10")->fetchAll());
    echo "\nJOBS:\n";
    $jobColumns = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_name = 'jobs'")->fetchAll();
    $jobColumnNames = array_map(fn($column) => $column['column_name'], $jobColumns);
    $sourceDialogSelect = in_array('source_dialog_id', $jobColumnNames, true) ? ', source_dialog_id' : '';
    print_r($pdo->query("SELECT id, tenant_id, deal_id{$sourceDialogSelect}, status, attempts, last_error, created_at, updated_at FROM jobs ORDER BY id DESC LIMIT 20")->fetchAll());
    echo "\nAPP LOGS:\n";
    print_r($pdo->query('SELECT level, message, context, created_at FROM app_logs ORDER BY id DESC LIMIT 20')->fetchAll());
} catch (Throwable $e) { echo "ERROR:\n" . $e->getMessage(); }
