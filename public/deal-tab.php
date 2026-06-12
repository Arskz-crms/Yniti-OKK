<?php

require __DIR__ . '/../src/autoload.php';

use App\Config\AppSettings;
use App\Config\Env;
use App\Repositories\AnalysisRepository;
use App\Repositories\JobRepository;
use App\Repositories\TenantRepository;
use App\Services\BitrixService;

Env::load(__DIR__ . '/../.env');

$input = array_merge($_GET, $_POST);
$placementOptions = $input['PLACEMENT_OPTIONS'] ?? $input['placement_options'] ?? '';
if (is_string($placementOptions) && $placementOptions !== '') {
    $decoded = json_decode($placementOptions, true);
    if (is_array($decoded)) {
        $input = array_merge($input, $decoded);
    }
}

$dealId = detectDealId($input);
$domain = detectDomain($input);
$tenant = $domain ? (new TenantRepository())->findByDomain($domain) : null;

if (!$tenant) {
    try {
        $tenant = firstTenant();
    } catch (Throwable $e) {
        $tenant = null;
    }
}

$state = [
    'title' => 'Проверка ИИ ОКК',
    'status' => 'Ожидает запуска',
    'detail' => 'Задача проверки ещё не найдена.',
    'progress' => 0,
    'tone' => 'idle',
    'job' => null,
    'analysis' => null,
    'deal_status' => null,
];

try {
    if (!$dealId) {
        throw new RuntimeException('Не удалось определить ID сделки.');
    }

    if (!$tenant) {
        throw new RuntimeException('Не найден установленный портал Bitrix24.');
    }

    $job = (new JobRepository())->findLatestForDeal((int)$tenant['id'], $dealId);
    $analysis = (new AnalysisRepository())->latestForDeal((int)$tenant['id'], $dealId);
    $dealStatus = null;

    try {
        $deal = (new BitrixService($tenant))->getDeal($dealId);
        $dealStatus = (string)($deal[AppSettings::field('status')] ?? '');
    } catch (Throwable $e) {
        $dealStatus = null;
    }

    $state = buildState($job, $analysis, $dealStatus);
    $state['job'] = $job;
    $state['analysis'] = $analysis;
    $state['deal_status'] = $dealStatus;
} catch (Throwable $e) {
    $state['status'] = 'Ошибка';
    $state['detail'] = $e->getMessage();
    $state['progress'] = 100;
    $state['tone'] = 'error';
}

function detectDealId(array $input): int
{
    foreach (['deal_id', 'DEAL_ID', 'entityId', 'ENTITY_ID', 'ID', 'id'] as $key) {
        if (!empty($input[$key]) && preg_match('/(\d+)/', (string)$input[$key], $m)) {
            return (int)$m[1];
        }
    }

    if (!empty($input['document_id'][2]) && preg_match('/DEAL_(\d+)/', (string)$input['document_id'][2], $m)) {
        return (int)$m[1];
    }

    return 0;
}

function detectDomain(array $input): string
{
    $auth = $input['auth'] ?? [];
    if (is_string($auth)) {
        $auth = json_decode($auth, true) ?: [];
    }

    $domain = $input['DOMAIN'] ?? $input['domain'] ?? $auth['domain'] ?? '';
    if (!$domain && !empty($auth['client_endpoint'])) {
        $domain = parse_url((string)$auth['client_endpoint'], PHP_URL_HOST) ?: '';
    }

    $domain = preg_replace('#^https?://#', '', (string)$domain);
    return strtolower(explode('/', $domain)[0]);
}

function firstTenant(): ?array
{
    $pdo = App\Database\Connection::get();
    $tenant = $pdo->query('SELECT * FROM tenants ORDER BY updated_at DESC, id DESC LIMIT 1')->fetch();
    return $tenant ?: null;
}

function buildState(?array $job, ?array $analysis, ?string $dealStatus): array
{
    if (!$job) {
        if ($analysis) {
            return [
                'title' => 'Проверка ИИ ОКК',
                'status' => 'Проверка завершена',
                'detail' => 'Итоговый балл: ' . (int)($analysis['total_score'] ?? 0) . ' из ' . (int)($analysis['max_score'] ?? 6),
                'progress' => 100,
                'tone' => 'done',
            ];
        }

        return [
            'title' => 'Проверка ИИ ОКК',
            'status' => 'Ожидает запуска',
            'detail' => 'Запустите бизнес-процесс проверки для этой сделки.',
            'progress' => 0,
            'tone' => 'idle',
        ];
    }

    if (($job['status'] ?? '') === 'failed') {
        return [
            'title' => 'Проверка ИИ ОКК',
            'status' => 'Ошибка проверки',
            'detail' => (string)($job['last_error'] ?? 'Неизвестная ошибка'),
            'progress' => 100,
            'tone' => 'error',
        ];
    }

    if (($job['status'] ?? '') === 'done' || $dealStatus === 'done' || $dealStatus === 'already_done') {
        $detail = $analysis
            ? 'Итоговый балл: ' . (int)($analysis['total_score'] ?? 0) . ' из ' . (int)($analysis['max_score'] ?? 6)
            : 'Результат записан в поля сделки.';

        return [
            'title' => 'Проверка ИИ ОКК',
            'status' => 'Проверка завершена',
            'detail' => $detail,
            'progress' => 100,
            'tone' => 'done',
        ];
    }

    $map = [
        'pending' => [5, 'Задача поставлена в очередь', 'Ожидает запуска cron-обработчика.'],
        'processing' => [10, 'Проверка запущена', 'Подготовка обработки сделки.'],
        'search_audio_in_deal_chat' => [10, 'Поиск аудио', 'Ищем последнее аудио в чате сделки.'],
        'download_audio_from_chat' => [25, 'Загрузка аудио', 'Скачиваем аудиофайл из Bitrix24.'],
        'transcribing' => [35, 'Расшифровка', 'Подготовка аудио к расшифровке.'],
        'transcribing_openai' => [45, 'Расшифровка OpenAI', 'Идёт преобразование аудио в текст.'],
        'transcribing_gemini' => [45, 'Расшифровка Gemini', 'Идёт преобразование аудио в текст.'],
        'analyzing' => [75, 'ИИ-оценка', 'Нейросеть оценивает звонок по критериям ОКК.'],
    ];

    $key = $dealStatus ?: (string)($job['status'] ?? 'pending');
    $step = $map[$key] ?? $map[(string)($job['status'] ?? 'pending')] ?? [15, 'Проверка выполняется', 'Статус: ' . $key];

    return [
        'title' => 'Проверка ИИ ОКК',
        'status' => $step[1],
        'detail' => $step[2],
        'progress' => $step[0],
        'tone' => 'active',
    ];
}

function h(?string $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$shouldRefresh = in_array($state['tone'], ['active', 'idle'], true);
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php if ($shouldRefresh): ?><meta http-equiv="refresh" content="10"><?php endif; ?>
    <title><?= h($state['title']) ?></title>
    <style>
        :root {
            --bg: #f6f8fb;
            --panel: #ffffff;
            --text: #172033;
            --muted: #65748b;
            --border: #dbe3ef;
            --accent: #1677ff;
            --done: #0f9f6e;
            --error: #d32f45;
        }

        * { box-sizing: border-box; }
        body { margin: 0; padding: 18px; background: var(--bg); color: var(--text); font-family: Arial, Helvetica, sans-serif; }
        .panel { max-width: 860px; background: var(--panel); border: 1px solid var(--border); border-radius: 8px; padding: 20px; }
        h1 { margin: 0 0 12px; font-size: 22px; line-height: 1.2; }
        .status { margin: 0 0 8px; font-size: 18px; font-weight: 700; }
        .detail { margin: 0 0 18px; color: var(--muted); line-height: 1.5; }
        .bar { height: 18px; overflow: hidden; border-radius: 999px; background: #e8eef7; border: 1px solid #d7e1ee; }
        .fill { width: <?= max(0, min(100, (int)$state['progress'])) ?>%; height: 100%; background: var(--accent); transition: width .4s ease; }
        .active .fill {
            background-image: linear-gradient(45deg, rgba(255,255,255,.22) 25%, transparent 25%, transparent 50%, rgba(255,255,255,.22) 50%, rgba(255,255,255,.22) 75%, transparent 75%, transparent);
            background-size: 28px 28px;
            animation: move 1s linear infinite;
        }
        .done .fill { background: var(--done); }
        .error .fill { background: var(--error); }
        .meta { display: flex; gap: 16px; flex-wrap: wrap; margin-top: 14px; color: var(--muted); font-size: 13px; }
        @keyframes move { from { background-position: 0 0; } to { background-position: 28px 0; } }
    </style>
</head>
<body>
<section class="panel <?= h($state['tone']) ?>">
    <h1><?= h($state['title']) ?></h1>
    <p class="status"><?= h($state['status']) ?></p>
    <p class="detail"><?= h($state['detail']) ?></p>
    <div class="bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= (int)$state['progress'] ?>">
        <div class="fill"></div>
    </div>
    <div class="meta">
        <span><?= (int)$state['progress'] ?>%</span>
        <?php if ($dealId): ?><span>Сделка #<?= (int)$dealId ?></span><?php endif; ?>
        <?php if (!empty($state['deal_status'])): ?><span>Статус: <?= h($state['deal_status']) ?></span><?php endif; ?>
        <?php if (!empty($state['job']['status'])): ?><span>Задача: <?= h($state['job']['status']) ?></span><?php endif; ?>
    </div>
</section>
</body>
</html>
