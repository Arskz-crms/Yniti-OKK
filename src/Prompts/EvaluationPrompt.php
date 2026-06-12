<?php

namespace App\Prompts;

use App\Config\AppSettings;

class EvaluationPrompt
{
    public const TRANSCRIPT_PLACEHOLDER = '{{transcript}}';

    public static function defaultTemplate(): string
    {
        return <<<PROMPT
Ты — строгий AI-аудитор отдела продаж.

Оценка бинарная: 1 — критерий явно выполнен; 0 — не выполнен, выполнен частично, неоднозначно или данных недостаточно. Если есть сомнение — ставь 0. Не придумывай факты.

Расшифровка:
{{transcript}}

Критерии:
1. contact: приветствие, представление, имя клиента, выявление ЛПР.
2. speech: понятная речь, уверенность, нет явных слов-паразитов/частых пауз.
3. programming: цель звонка, структура, побудители вроде "давайте".
4. qualification: потребности, открытые вопросы, объём, периодичность, доп. потребности.
5. offer: конкретный оффер под потребность, выгода/акция/скидка/спецусловия.
6. closing: призыв к действию, следующий шаг, подтверждение клиента.

Верни только JSON без markdown.
PROMPT;
    }

    public static function build(string $transcript): string
    {
        $template = AppSettings::get('evaluation_prompt', self::defaultTemplate()) ?: self::defaultTemplate();

        if (strpos($template, self::TRANSCRIPT_PLACEHOLDER) !== false) {
            return str_replace(self::TRANSCRIPT_PLACEHOLDER, $transcript, $template);
        }

        return rtrim($template) . "\n\nРасшифровка:\n" . $transcript;
    }

    public static function schema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'summary' => ['type' => 'string'],
                'scores' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => [
                        'contact' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 1],
                        'speech' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 1],
                        'programming' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 1],
                        'qualification' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 1],
                        'offer' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 1],
                        'closing' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 1],
                        'total' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 6],
                    ],
                    'required' => ['contact', 'speech', 'programming', 'qualification', 'offer', 'closing', 'total'],
                ],
                'criteria_explanations' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => [
                        'contact' => ['type' => 'string'],
                        'speech' => ['type' => 'string'],
                        'programming' => ['type' => 'string'],
                        'qualification' => ['type' => 'string'],
                        'offer' => ['type' => 'string'],
                        'closing' => ['type' => 'string'],
                    ],
                    'required' => ['contact', 'speech', 'programming', 'qualification', 'offer', 'closing'],
                ],
                'mistakes' => ['type' => 'array', 'items' => ['type' => 'string']],
                'recommendations' => ['type' => 'array', 'items' => ['type' => 'string']],
            ],
            'required' => ['summary', 'scores', 'criteria_explanations', 'mistakes', 'recommendations'],
        ];
    }
}
