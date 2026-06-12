<?php
file_put_contents(__DIR__ . '/../logs/incoming.log', date('Y-m-d H:i:s') . "\nMETHOD: " . ($_SERVER['REQUEST_METHOD'] ?? '') . "\nURI: " . ($_SERVER['REQUEST_URI'] ?? '') . "\nGET: " . json_encode($_GET, JSON_UNESCAPED_UNICODE) . "\nPOST: " . json_encode($_POST, JSON_UNESCAPED_UNICODE) . "\nRAW: " . file_get_contents('php://input') . "\n-----------------------------\n", FILE_APPEND);
require __DIR__ . '/../src/autoload.php';
use App\Config\Env;
use App\Repositories\TenantRepository;
use App\Repositories\JobRepository;
use App\Utils\Logger;
Env::load(__DIR__ . '/../.env');
header('Content-Type: application/json; charset=utf-8');
try {
    $raw = file_get_contents('php://input');
    $json = json_decode($raw, true);
    if (!is_array($json)) $json = [];
    $input = array_merge($_GET, $_POST, $json);
    $dealId = (int)($input['deal_id'] ?? 0);
    if (!$dealId && !empty($input['document_id'][2]) && preg_match('/DEAL_(\d+)/', $input['document_id'][2], $m)) $dealId = (int)$m[1];
    $domain = $input['domain'] ?? ($input['auth']['domain'] ?? '');
    $dialogId = $input['dialog_id'] ?? $input['DIALOG_ID'] ?? $input['chat_id'] ?? $input['CHAT_ID'] ?? null;
    if (!$dealId) throw new RuntimeException('deal_id not found');
    if (!$domain) throw new RuntimeException('domain not found');
    $tenant = (new TenantRepository())->findByDomain($domain);
    if (!$tenant) throw new RuntimeException('tenant not found for domain: ' . $domain . '. Install Local App first.');
    (new JobRepository())->enqueue((int)$tenant['id'], $dealId, $dialogId ? (string)$dialogId : null);
    Logger::info('Analysis job queued from BP', ['tenant_id' => $tenant['id'], 'domain' => $domain, 'deal_id' => $dealId, 'dialog_id' => $dialogId]);
    echo json_encode(['success' => true, 'queued' => true, 'deal_id' => $dealId, 'domain' => $domain, 'dialog_id' => $dialogId], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    Logger::error('start-analysis failed', ['error' => $e->getMessage(), 'get' => $_GET, 'post' => $_POST]);
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
