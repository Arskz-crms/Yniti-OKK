<?php

require __DIR__ . '/../src/autoload.php';

use App\Config\Env;
use App\Config\AppSettings;
use App\Repositories\JobRepository;
use App\Repositories\TenantRepository;
use App\Repositories\AnalysisRepository;
use App\Services\BitrixService;
use App\Services\BitrixChatAudioService;
use App\Services\AudioService;
use App\Services\OpenAIService;
use App\Services\GeminiService;
use App\Services\AnalysisService;
use App\Utils\Logger;

Env::load(__DIR__ . '/../.env');

file_put_contents(__DIR__ . '/../logs/worker-start.log', date('Y-m-d H:i:s') . " worker started\n", FILE_APPEND);

$jobRepo = new JobRepository();
$tenantRepo = new TenantRepository();
$analysisRepo = new AnalysisRepository();
$jobs = $jobRepo->nextPending(3);

file_put_contents(__DIR__ . '/../logs/worker-debug.log', date('Y-m-d H:i:s') . " jobs found: " . count($jobs) . "\n", FILE_APPEND);

foreach ($jobs as $job) {
    $bitrix = null;

    try {
        file_put_contents(__DIR__ . '/../logs/worker-debug.log', date('Y-m-d H:i:s') . " processing job: " . json_encode($job, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);

        $tenant = $tenantRepo->findById((int)$job['tenant_id']);
        if (!$tenant) throw new RuntimeException('Tenant not found');

        $dealId = (int)$job['deal_id'];
        $bitrix = new BitrixService($tenant);
        $deal = $bitrix->getDeal($dealId);

        $processedField = AppSettings::field('processed');
        $statusField = AppSettings::field('status');
        $lastFileField = AppSettings::field('last_file_id');

        $bitrix->updateDeal($dealId, [$statusField => 'search_audio_in_deal_chat']);
        Logger::info('Searching audio in deal chat', ['deal_id' => $dealId]);

        $audioMeta = (new BitrixChatAudioService($bitrix))->findLatestAudioForDeal($dealId, $job['source_dialog_id'] ?? null);
        $latestFileId = (string)$audioMeta['file_id'];
        $latestFileName = (string)$audioMeta['name'];

        Logger::info('Audio found in deal chat', ['deal_id' => $dealId, 'file_id' => $latestFileId, 'file_name' => $latestFileName, 'dialog_id' => $audioMeta['dialog_id'] ?? null]);

        $alreadyProcessedFileId = (string)($deal[$lastFileField] ?? '');
        if (($deal[$processedField] ?? '') === 'Y' && $alreadyProcessedFileId === $latestFileId) {
            $jobRepo->markDone((int)$job['id']);
            Logger::info('Deal audio already processed', ['job_id' => $job['id'], 'deal_id' => $dealId, 'file_id' => $latestFileId]);
            continue;
        }

        if ($analysisRepo->wasFileProcessed((int)$tenant['id'], $dealId, $latestFileId)) {
            $bitrix->updateDeal($dealId, [$statusField => 'already_done', $processedField => 'Y', $lastFileField => $latestFileId]);
            $jobRepo->markDone((int)$job['id']);
            continue;
        }

        $bitrix->updateDeal($dealId, [$statusField => 'download_audio_from_chat']);
        $audioPath = (new AudioService())->downloadFromBitrix($audioMeta['download_url'], $dealId, $latestFileName);
        Logger::info('Audio downloaded', ['deal_id' => $dealId, 'file_id' => $latestFileId, 'audio_path' => $audioPath, 'size' => file_exists($audioPath) ? filesize($audioPath) : null]);

        $bitrix->updateDeal($dealId, [$statusField => 'transcribing']);

        $sizeMb = filesize($audioPath) / 1024 / 1024;
        $openAiMaxMb = (int)Env::get('OPENAI_MAX_AUDIO_MB', '25');
        $analysisProvider = AppSettings::get('analysis_provider', 'openai');

        if ($analysisProvider === 'gemini') {
            Logger::info('Using Gemini transcription because Gemini is selected in settings', ['deal_id' => $dealId, 'audio_path' => $audioPath, 'size_mb' => round($sizeMb, 2)]);
            $bitrix->updateDeal($dealId, [$statusField => 'transcribing_gemini']);
            $transcript = (new GeminiService())->transcribe($audioPath);
        } elseif ($sizeMb > $openAiMaxMb) {
            Logger::info('Audio is bigger than OpenAI limit, using Gemini transcription', ['deal_id' => $dealId, 'audio_path' => $audioPath, 'size_mb' => round($sizeMb, 2), 'openai_max_mb' => $openAiMaxMb]);
            $bitrix->updateDeal($dealId, [$statusField => 'transcribing_gemini']);
            $transcript = (new GeminiService())->transcribe($audioPath);
        } else {
            Logger::info('Audio is within OpenAI limit, using OpenAI transcription', ['deal_id' => $dealId, 'audio_path' => $audioPath, 'size_mb' => round($sizeMb, 2), 'openai_max_mb' => $openAiMaxMb]);
            $bitrix->updateDeal($dealId, [$statusField => 'transcribing_openai']);
            $transcript = (new OpenAIService())->transcribe($audioPath);
        }

        @unlink($audioPath);

        if (trim($transcript) === '') throw new RuntimeException('Transcript is empty');

        Logger::info('Audio transcribed', ['deal_id' => $dealId, 'file_id' => $latestFileId, 'transcript_length' => mb_strlen($transcript)]);
        $bitrix->updateDeal($dealId, [$statusField => 'analyzing']);

        $result = (new AnalysisService())->analyze($transcript);
        if (empty($result['scores']) || !isset($result['scores']['total'])) throw new RuntimeException('Invalid analysis result: scores.total missing');

        $analysisRepo->save((int)$tenant['id'], $dealId, $latestFileId, $latestFileName, $transcript, $result);

        $fields = [
            $processedField => 'Y',
            $statusField => 'done',
            $lastFileField => $latestFileId,
            AppSettings::field('transcript') => mb_substr($transcript, 0, 60000),
            AppSettings::field('score_total') => (int)$result['scores']['total'],
            AppSettings::field('score_contact') => (int)$result['scores']['contact'],
            AppSettings::field('score_speech') => (int)$result['scores']['speech'],
            AppSettings::field('score_programming') => (int)$result['scores']['programming'],
            AppSettings::field('score_qualification') => (int)$result['scores']['qualification'],
            AppSettings::field('score_offer') => (int)$result['scores']['offer'],
            AppSettings::field('score_closing') => (int)$result['scores']['closing'],
            AppSettings::field('summary') => mb_substr((string)($result['summary'] ?? ''), 0, 10000),
            AppSettings::field('mistakes') => mb_substr(implode("\n", $result['mistakes'] ?? []), 0, 10000),
            AppSettings::field('recommendations') => mb_substr(implode("\n", $result['recommendations'] ?? []), 0, 10000),
        ];

        $bitrix->updateDeal($dealId, $fields);
        $jobRepo->markDone((int)$job['id']);
        Logger::info('Analysis job done', ['job_id' => $job['id'], 'deal_id' => $dealId, 'file_id' => $latestFileId, 'file_name' => $latestFileName, 'total' => $result['scores']['total'] ?? null]);
    } catch (Throwable $e) {
        $jobRepo->markFailed((int)$job['id'], $e->getMessage(), (int)$job['attempts'] + 1);
        Logger::error('Job failed', ['job_id' => $job['id'], 'deal_id' => $job['deal_id'], 'error' => $e->getMessage()]);
        try {
            if ($bitrix) {
                $bitrix->updateDeal((int)$job['deal_id'], [AppSettings::field('status') => 'error: ' . mb_substr($e->getMessage(), 0, 200)]);
            }
        } catch (Throwable $inner) {
            Logger::error('Failed to update Bitrix error status', ['job_id' => $job['id'], 'deal_id' => $job['deal_id'], 'error' => $inner->getMessage()]);
        }
    }
}
