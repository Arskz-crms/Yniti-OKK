<?php

require __DIR__ . '/../src/autoload.php';

use App\Config\AppSettings;
use App\Config\Env;

Env::load(__DIR__ . '/../.env');

$secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => $secure,
    'httponly' => true,
    'samesite' => $secure ? 'None' : 'Lax',
]);
session_start();

$accessToken = Env::get('SETTINGS_ACCESS_TOKEN', '');
$requestToken = (string)($_GET['token'] ?? $_POST['token'] ?? '');
$hasValidToken = $accessToken && hash_equals($accessToken, $requestToken);
$hasBitrixContext = !empty($_REQUEST['DOMAIN']) || !empty($_REQUEST['domain']) || !empty($_REQUEST['member_id']) || !empty($_REQUEST['auth']);

if ($hasValidToken || $hasBitrixContext) {
    $_SESSION['buildai_settings_allowed'] = true;
}

if (empty($_SESSION['buildai_settings_allowed'])) {
    http_response_code(403);
    echo 'Откройте страницу внутри локального приложения Битрикс24 или добавьте ?token=SETTINGS_ACCESS_TOKEN.';
    exit;
}

$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        AppSettings::save($_POST);
        $message = 'Настройки сохранены.';
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$settings = AppSettings::all();
$fieldLabels = AppSettings::fieldLabels();

function h(?string $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function selected(string $current, string $value): string
{
    return $current === $value ? ' selected' : '';
}
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>BuildAI настройки</title>
    <style>
        :root {
            color-scheme: light;
            --bg: #f5f7fb;
            --panel: #ffffff;
            --text: #1f2937;
            --muted: #64748b;
            --border: #d8e0ec;
            --accent: #1f7aec;
            --accent-dark: #155cc0;
            --danger-bg: #fff1f2;
            --danger: #be123c;
            --success-bg: #ecfdf5;
            --success: #047857;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            min-height: 100vh;
            background: var(--bg);
            color: var(--text);
            font-family: Arial, Helvetica, sans-serif;
        }

        .page {
            width: min(1080px, calc(100% - 32px));
            margin: 0 auto;
            padding: 28px 0;
        }

        .header {
            margin-bottom: 18px;
        }

        h1 {
            margin: 0 0 8px;
            font-size: 28px;
            line-height: 1.2;
        }

        h2 {
            margin: 28px 0 14px;
            font-size: 20px;
            line-height: 1.25;
        }

        .subtitle,
        .hint {
            color: var(--muted);
            line-height: 1.5;
        }

        .subtitle {
            margin: 0;
        }

        form {
            background: var(--panel);
            border: 1px solid var(--border);
            border-radius: 8px;
            padding: 24px;
            box-shadow: 0 10px 30px rgba(15, 23, 42, 0.07);
        }

        .grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 18px;
        }

        .field {
            display: flex;
            flex-direction: column;
            gap: 7px;
        }

        .field.full {
            grid-column: 1 / -1;
        }

        label {
            font-weight: 700;
            font-size: 14px;
        }

        .hint {
            font-size: 13px;
        }

        input,
        select,
        textarea {
            width: 100%;
            border: 1px solid var(--border);
            border-radius: 6px;
            padding: 11px 12px;
            color: var(--text);
            background: #fff;
            font: inherit;
        }

        textarea {
            min-height: 320px;
            resize: vertical;
            font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
            font-size: 13px;
            line-height: 1.5;
        }

        input:focus,
        select:focus,
        textarea:focus {
            border-color: var(--accent);
            outline: 3px solid rgba(31, 122, 236, 0.16);
        }

        .notice {
            margin-bottom: 16px;
            border-radius: 6px;
            padding: 12px 14px;
            font-weight: 700;
        }

        .notice.success {
            background: var(--success-bg);
            color: var(--success);
        }

        .notice.error {
            background: var(--danger-bg);
            color: var(--danger);
        }

        .actions {
            display: flex;
            justify-content: flex-end;
            margin-top: 22px;
        }

        button {
            border: 0;
            border-radius: 6px;
            padding: 12px 18px;
            background: var(--accent);
            color: #fff;
            font: inherit;
            font-weight: 700;
            cursor: pointer;
        }

        button:hover {
            background: var(--accent-dark);
        }

        @media (max-width: 760px) {
            .grid {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>
<body>
<main class="page">
    <header class="header">
        <h1>BuildAI</h1>
        <p class="subtitle">Настройки AI-оценки и соответствия полей сделки Битрикс24.</p>
    </header>

    <?php if ($message): ?>
        <div class="notice success"><?= h($message) ?></div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="notice error"><?= h($error) ?></div>
    <?php endif; ?>

    <form method="post">
        <?php if ($requestToken): ?>
            <input type="hidden" name="token" value="<?= h($requestToken) ?>">
        <?php endif; ?>

        <h2>Настройки нейронки</h2>
        <div class="grid">
            <div class="field">
                <label for="analysis_provider">Модель нейронки для оценки</label>
                <select id="analysis_provider" name="analysis_provider">
                    <option value="openai"<?= selected($settings['analysis_provider'], 'openai') ?>>OpenAI ChatGPT</option>
                    <option value="gemini"<?= selected($settings['analysis_provider'], 'gemini') ?>>Gemini</option>
                </select>
                <div class="hint">При выборе Gemini расшифровка и оценка будут выполняться через Gemini.</div>
            </div>

            <div class="field">
                <label for="openai_analysis_model">OpenAI модель</label>
                <input id="openai_analysis_model" name="openai_analysis_model" value="<?= h($settings['openai_analysis_model']) ?>" autocomplete="off">
            </div>

            <div class="field">
                <label for="openai_api_key">OpenAI API-токен</label>
                <input id="openai_api_key" name="openai_api_key" value="<?= h($settings['openai_api_key']) ?>" autocomplete="off">
            </div>

            <div class="field">
                <label for="gemini_analysis_model">Gemini модель</label>
                <input id="gemini_analysis_model" name="gemini_analysis_model" value="<?= h($settings['gemini_analysis_model']) ?>" autocomplete="off">
            </div>

            <div class="field">
                <label for="gemini_transcribe_model">Gemini модель для расшифровки</label>
                <input id="gemini_transcribe_model" name="gemini_transcribe_model" value="<?= h($settings['gemini_transcribe_model']) ?>" autocomplete="off">
                <div class="hint">Например: gemini-3.5-flash или gemini-flash-latest.</div>
            </div>

            <div class="field">
                <label for="gemini_api_key">Gemini API-токен</label>
                <input id="gemini_api_key" name="gemini_api_key" value="<?= h($settings['gemini_api_key']) ?>" autocomplete="off">
            </div>

            <div class="field full">
                <label for="evaluation_prompt">Промпт для оценки</label>
                <textarea id="evaluation_prompt" name="evaluation_prompt"><?= h($settings['evaluation_prompt']) ?></textarea>
                <div class="hint">Используйте {{transcript}} в месте подстановки расшифровки. Если метки нет, расшифровка будет добавлена в конец.</div>
            </div>
        </div>

        <h2>Соответствие полей сделки</h2>
        <div class="grid">
            <?php foreach ($fieldLabels as $key => $label): ?>
                <div class="field">
                    <label for="field_<?= h($key) ?>"><?= h($label) ?></label>
                    <input id="field_<?= h($key) ?>" name="fields[<?= h($key) ?>]" value="<?= h($settings['fields'][$key] ?? '') ?>" autocomplete="off">
                </div>
            <?php endforeach; ?>
        </div>

        <div class="actions">
            <button type="submit">Сохранить</button>
        </div>
    </form>
</main>
</body>
</html>
