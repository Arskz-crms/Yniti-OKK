<?php
require __DIR__ . '/../src/autoload.php';
use App\Config\Env;
use App\Repositories\TenantRepository;
use App\Services\BitrixService;
use App\Utils\Logger;
Env::load(__DIR__ . '/../.env');
try {
    file_put_contents(__DIR__ . '/../logs/install.log', date('Y-m-d H:i:s') . "\nREQUEST: " . json_encode($_REQUEST, JSON_UNESCAPED_UNICODE) . "\n-----------------------------\n", FILE_APPEND);
    $auth = $_REQUEST['auth'] ?? [];
    if (is_string($auth)) $auth = json_decode($auth, true) ?: [];
    if (empty($auth)) {
        $auth = ['domain' => $_REQUEST['DOMAIN'] ?? $_REQUEST['domain'] ?? null, 'access_token' => $_REQUEST['AUTH_ID'] ?? null, 'refresh_token' => $_REQUEST['REFRESH_ID'] ?? null, 'expires_in' => $_REQUEST['AUTH_EXPIRES'] ?? 3600, 'member_id' => $_REQUEST['member_id'] ?? null, 'client_endpoint' => $_REQUEST['SERVER_ENDPOINT'] ?? null];
    }
    foreach (['access_token' => 'AUTH_ID', 'refresh_token' => 'REFRESH_ID', 'domain' => 'DOMAIN', 'expires_in' => 'AUTH_EXPIRES', 'member_id' => 'member_id'] as $k => $r) {
        if (empty($auth[$k]) && !empty($_REQUEST[$r])) $auth[$k] = $_REQUEST[$r];
    }
    $tenant = (new TenantRepository())->upsertFromAuth($auth);
    Logger::info('App installed', ['tenant_id' => $tenant['id'], 'domain' => $tenant['domain'], 'has_access_token' => !empty($tenant['access_token']), 'has_refresh_token' => !empty($tenant['refresh_token'])]);
    try {
        $appUrl = rtrim((string)Env::get('APP_URL', ''), '/');
        if (!$appUrl) {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $appUrl = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? '');
        }

        (new BitrixService($tenant))->call('placement.bind', [
            'PLACEMENT' => 'CRM_DEAL_DETAIL_TAB',
            'HANDLER' => $appUrl . '/public/deal-tab.php',
            'TITLE' => 'Проверка ИИ ОКК',
            'DESCRIPTION' => 'Статус проверки ИИ ОКК',
        ]);
        Logger::info('Bitrix placement bound', ['placement' => 'CRM_DEAL_DETAIL_TAB', 'handler' => $appUrl . '/public/deal-tab.php']);
    } catch (Throwable $e) {
        Logger::error('Bitrix placement bind failed', ['error' => $e->getMessage()]);
    }
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => $secure ? 'None' : 'Lax',
    ]);
    session_start();
    $_SESSION['buildai_settings_allowed'] = true;
    header('Location: index.php?installed=1');
    exit;
} catch (Throwable $e) {
    Logger::error('Install failed', ['error' => $e->getMessage(), 'request' => $_REQUEST]);
    http_response_code(500);
    echo 'Install error: ' . htmlspecialchars($e->getMessage());
}
