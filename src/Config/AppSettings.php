<?php

namespace App\Config;

use App\Prompts\EvaluationPrompt;

class AppSettings
{
    private const FILE = __DIR__ . '/../../config/settings.json';

    private const FIELD_DEFAULTS = [
        'processed' => 'UF_CRM_AI_PROCESSED',
        'status' => 'UF_CRM_AI_STATUS',
        'transcript' => 'UF_CRM_AI_TRANSCRIPT',
        'last_file_id' => 'UF_CRM_AI_LAST_FILE_ID',
        'score_total' => 'UF_CRM_AI_SCORE_TOTAL',
        'score_contact' => 'UF_CRM_AI_SCORE_CONTACT',
        'score_speech' => 'UF_CRM_AI_SCORE_SPEECH',
        'score_programming' => 'UF_CRM_AI_SCORE_PROGRAMMING',
        'score_qualification' => 'UF_CRM_AI_SCORE_QUALIFICATION',
        'score_offer' => 'UF_CRM_AI_SCORE_OFFER',
        'score_closing' => 'UF_CRM_AI_SCORE_CLOSING',
        'summary' => 'UF_CRM_AI_SUMMARY',
        'mistakes' => 'UF_CRM_AI_MISTAKES',
        'recommendations' => 'UF_CRM_AI_RECOMMENDATIONS',
    ];

    private const FIELD_ENV_KEYS = [
        'processed' => 'UF_CRM_AI_PROCESSED',
        'status' => 'UF_CRM_AI_STATUS',
        'transcript' => 'UF_CRM_AI_TRANSCRIPT',
        'last_file_id' => 'UF_CRM_AI_LAST_FILE_ID',
        'score_total' => 'UF_CRM_AI_SCORE_TOTAL',
        'score_contact' => 'UF_CRM_AI_SCORE_CONTACT',
        'score_speech' => 'UF_CRM_AI_SCORE_SPEECH',
        'score_programming' => 'UF_CRM_AI_SCORE_PROGRAMMING',
        'score_qualification' => 'UF_CRM_AI_SCORE_QUALIFICATION',
        'score_offer' => 'UF_CRM_AI_SCORE_OFFER',
        'score_closing' => 'UF_CRM_AI_SCORE_CLOSING',
        'summary' => 'UF_CRM_AI_SUMMARY',
        'mistakes' => 'UF_CRM_AI_MISTAKES',
        'recommendations' => 'UF_CRM_AI_RECOMMENDATIONS',
    ];

    private static ?array $data = null;

    public static function all(): array
    {
        $saved = self::saved();

        return [
            'analysis_provider' => self::normalizeProvider($saved['analysis_provider'] ?? Env::get('AI_PROVIDER', 'openai')),
            'evaluation_prompt' => (string)($saved['evaluation_prompt'] ?? Env::get('EVALUATION_PROMPT', EvaluationPrompt::defaultTemplate())),
            'openai_api_key' => (string)($saved['openai_api_key'] ?? Env::get('OPENAI_API_KEY', '')),
            'openai_analysis_model' => (string)($saved['openai_analysis_model'] ?? Env::get('OPENAI_ANALYSIS_MODEL', 'gpt-4o-mini')),
            'gemini_api_key' => (string)($saved['gemini_api_key'] ?? Env::get('GEMINI_API_KEY', '')),
            'gemini_transcribe_model' => (string)($saved['gemini_transcribe_model'] ?? Env::get('GEMINI_TRANSCRIBE_MODEL', 'gemini-3.5-flash')),
            'gemini_analysis_model' => (string)($saved['gemini_analysis_model'] ?? Env::get('GEMINI_ANALYSIS_MODEL', Env::get('GEMINI_TRANSCRIBE_MODEL', 'gemini-3.5-flash'))),
            'fields' => self::fields(is_array($saved['fields'] ?? null) ? $saved['fields'] : []),
        ];
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        $settings = self::all();
        return array_key_exists($key, $settings) ? (string)$settings[$key] : $default;
    }

    public static function field(string $key): string
    {
        $settings = self::all();
        return (string)($settings['fields'][$key] ?? self::FIELD_DEFAULTS[$key] ?? '');
    }

    public static function fieldLabels(): array
    {
        return [
            'processed' => 'Флаг обработки сделки',
            'status' => 'Статус AI-обработки',
            'transcript' => 'Расшифровка звонка',
            'last_file_id' => 'ID последнего аудиофайла',
            'score_total' => 'Итоговый балл',
            'score_contact' => 'Баллы: контакт',
            'score_speech' => 'Баллы: речь',
            'score_programming' => 'Баллы: программирование',
            'score_qualification' => 'Баллы: квалификация',
            'score_offer' => 'Баллы: оффер',
            'score_closing' => 'Баллы: закрытие',
            'summary' => 'Краткое резюме',
            'mistakes' => 'Ошибки',
            'recommendations' => 'Рекомендации',
        ];
    }

    public static function save(array $input): void
    {
        $settings = self::all();

        $settings['analysis_provider'] = self::normalizeProvider((string)($input['analysis_provider'] ?? $settings['analysis_provider']));
        $settings['evaluation_prompt'] = trim((string)($input['evaluation_prompt'] ?? $settings['evaluation_prompt']));
        $settings['openai_api_key'] = trim((string)($input['openai_api_key'] ?? $settings['openai_api_key']));
        $settings['openai_analysis_model'] = trim((string)($input['openai_analysis_model'] ?? $settings['openai_analysis_model']));
        $settings['gemini_api_key'] = trim((string)($input['gemini_api_key'] ?? $settings['gemini_api_key']));
        $settings['gemini_transcribe_model'] = trim((string)($input['gemini_transcribe_model'] ?? $settings['gemini_transcribe_model']));
        $settings['gemini_analysis_model'] = trim((string)($input['gemini_analysis_model'] ?? $settings['gemini_analysis_model']));
        $settings['fields'] = self::fields(is_array($input['fields'] ?? null) ? $input['fields'] : $settings['fields']);

        if ($settings['evaluation_prompt'] === '') {
            throw new \InvalidArgumentException('Промпт для оценки не может быть пустым.');
        }

        $apiKeyField = $settings['analysis_provider'] === 'gemini' ? 'gemini_api_key' : 'openai_api_key';
        if ($settings[$apiKeyField] === '') {
            throw new \InvalidArgumentException('API-токен выбранной нейронки не может быть пустым.');
        }

        foreach ($settings['fields'] as $key => $fieldName) {
            if ($fieldName === '') {
                throw new \InvalidArgumentException('Поле "' . (self::fieldLabels()[$key] ?? $key) . '" не может быть пустым.');
            }

            if (!preg_match('/^[A-Z0-9_]+$/', $fieldName)) {
                throw new \InvalidArgumentException('Поле "' . (self::fieldLabels()[$key] ?? $key) . '" должно быть кодом Bitrix вида UF_CRM_...');
            }
        }

        $dir = dirname(self::FILE);
        if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
            throw new \RuntimeException('Не удалось создать папку настроек.');
        }

        $json = json_encode($settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new \RuntimeException('Не удалось подготовить JSON настроек.');
        }

        if (file_put_contents(self::FILE, $json . "\n", LOCK_EX) === false) {
            throw new \RuntimeException('Не удалось сохранить настройки.');
        }

        @chmod(self::FILE, 0600);
        self::$data = $settings;
    }

    private static function saved(): array
    {
        if (self::$data !== null) {
            return self::$data;
        }

        if (!file_exists(self::FILE)) {
            self::$data = [];
            return self::$data;
        }

        $json = json_decode((string)file_get_contents(self::FILE), true);
        self::$data = is_array($json) ? $json : [];
        return self::$data;
    }

    private static function normalizeProvider(?string $provider): string
    {
        return strtolower((string)$provider) === 'gemini' ? 'gemini' : 'openai';
    }

    private static function fields(array $savedFields): array
    {
        $fields = [];

        foreach (self::FIELD_DEFAULTS as $key => $default) {
            $envKey = self::FIELD_ENV_KEYS[$key] ?? $default;
            $value = $savedFields[$key] ?? Env::get($envKey, $default);
            $fields[$key] = strtoupper(trim((string)$value));
        }

        return $fields;
    }
}
