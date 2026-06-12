# BuildAI — Bitrix24 Deal Chat Audio QA

Последняя версия проекта под PS.kz shared hosting.

## Что включено

- PHP без Composer.
- Поддержка PostgreSQL и MySQL через `DB_CONNECTION`.
- Bitrix24 Local App.
- Запуск из бизнес-процесса через `/api/start-analysis.php`.
- Аудио берётся из чата обсуждения сделки.
- OpenAI transcription для аудио до 25 МБ.
- Gemini Files API для аудио больше 25 МБ.
- Анализ через OpenAI.
- Бинарная оценка критериев: 1/0.
- Итоговый балл: 0–6.

## Установка

1. Загрузить проект в `/var/www/vhosts/crms.kz/buildai.kz/`.
2. Скопировать `.env.example` в `.env`.
3. Заполнить `DB_PASSWORD`, `BITRIX_CLIENT_ID`, `BITRIX_CLIENT_SECRET`, `OPENAI_API_KEY`, `GEMINI_API_KEY`, `SETTINGS_ACCESS_TOKEN`.
4. Импортировать схему базы:
   - PostgreSQL: `schema.sql`
   - MySQL: `schema.mysql.sql`
5. Создать Local App в Bitrix24:

```text
Install path: https://buildai.kz/public/install.php
Handler path: https://buildai.kz/public/index.php
```

Права: `CRM`, `IM`, `Disk`, `User`.

При установке приложение дополнительно привязывает вкладку сделки:

```text
Проверка ИИ ОКК
```

Handler вкладки:

```text
https://buildai.kz/public/deal-tab.php
```

Во вкладке показывается статус проверки и анимированная строка прогресса. Во время обработки страница обновляется автоматически.

6. В бизнес-процессе сделки вызвать:

```text
https://buildai.kz/api/start-analysis.php?deal_id={{ID}}&domain=yniti.bitrix24.kz
```

7. В PS.kz/Plesk поставить CRON:

```bash
*/2 * * * * /usr/bin/php /var/www/vhosts/crms.kz/buildai.kz/cron/worker.php >> /var/www/vhosts/crms.kz/buildai.kz/logs/cron.log 2>&1
```

## Поля сделки Bitrix24

- `UF_CRM_AI_PROCESSED` — строка, `Y/N`.
- `UF_CRM_AI_STATUS` — строка.
- `UF_CRM_AI_TRANSCRIPT` — многострочный текст.
- `UF_CRM_AI_LAST_FILE_ID` — строка.
- `UF_CRM_AI_SCORE_TOTAL` — число, 0–6.
- `UF_CRM_AI_SCORE_CONTACT` — число, 0/1.
- `UF_CRM_AI_SCORE_SPEECH` — число, 0/1.
- `UF_CRM_AI_SCORE_PROGRAMMING` — число, 0/1.
- `UF_CRM_AI_SCORE_QUALIFICATION` — число, 0/1.
- `UF_CRM_AI_SCORE_OFFER` — число, 0/1.
- `UF_CRM_AI_SCORE_CLOSING` — число, 0/1.
- `UF_CRM_AI_SUMMARY` — многострочный текст.
- `UF_CRM_AI_MISTAKES` — многострочный текст.
- `UF_CRM_AI_RECOMMENDATIONS` — многострочный текст.

## Проверка

```text
https://buildai.kz/public/db-check.php?token=123456
```

После проверки лучше удалить `public/db-check.php`.

## База данных

PostgreSQL:

```env
DB_CONNECTION=pgsql
DB_HOST=srv-db-pgsql01.ps.kz
DB_PORT=5432
DB_DATABASE=crmskz_buildai
DB_USERNAME=crmskz_db
DB_PASSWORD=CHANGE_ME
```

MySQL:

```env
DB_CONNECTION=mysql
DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=crmskz_buildai
DB_USERNAME=crmskz_db
DB_PASSWORD=CHANGE_ME
DB_CHARSET=utf8mb4
```

## Настройки AI

Откройте страницу:

```text
https://buildai.kz/public/settings.php?token=SETTINGS_ACCESS_TOKEN
```

На странице можно изменить:

- промпт для оценки;
- провайдера оценки: OpenAI ChatGPT или Gemini;
- модель оценки для OpenAI и Gemini;
- API-токены OpenAI и Gemini.

Сохранённые значения записываются в `config/settings.json` и имеют приоритет над `.env`. При выборе Gemini расшифровка и оценка выполняются через Gemini. При выборе OpenAI аудио до `OPENAI_MAX_AUDIO_MB` расшифровывается через OpenAI, а более крупные файлы — через Gemini.
