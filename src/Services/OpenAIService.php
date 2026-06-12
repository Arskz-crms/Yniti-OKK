<?php

namespace App\Services;

use App\Config\Env;
use App\Config\AppSettings;
use App\Prompts\EvaluationPrompt;

class OpenAIService
{
    private string $apiKey;

    public function __construct()
    {
        $this->apiKey = AppSettings::get('openai_api_key', Env::get('OPENAI_API_KEY'));
        if (!$this->apiKey) throw new \RuntimeException('OPENAI_API_KEY is empty');
    }

    public function transcribe(string $audioPath): string
    {
        if (!file_exists($audioPath)) throw new \RuntimeException("Audio file not found: {$audioPath}");
        $model = Env::get('OPENAI_TRANSCRIBE_MODEL', 'gpt-4o-transcribe');
        if (!in_array($model, ['gpt-4o-transcribe', 'gpt-4o-mini-transcribe', 'whisper-1'], true)) {
            throw new \RuntimeException('Blocked unsupported transcribe model: ' . $model);
        }
        $mime = function_exists('mime_content_type') ? mime_content_type($audioPath) : 'audio/mp4';
        file_put_contents(__DIR__ . '/../../logs/openai-requests.log', date('Y-m-d H:i:s') . " endpoint=audio/transcriptions model={$model} file={$audioPath} mime={$mime} size=" . filesize($audioPath) . "\n", FILE_APPEND);
        file_put_contents(__DIR__ . '/../../logs/openai-audio-debug.log', date('Y-m-d H:i:s') . "\naudio_path={$audioPath}\nsize=" . filesize($audioPath) . "\nmime={$mime}\nfirst_bytes_hex=" . bin2hex(file_get_contents($audioPath, false, null, 0, 32)) . "\n-----------------------------\n", FILE_APPEND);
        $post = ['model' => $model, 'file' => new \CURLFile($audioPath, $mime, basename($audioPath)), 'response_format' => 'json'];
        $ch = curl_init('https://api.openai.com/v1/audio/transcriptions');
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $this->apiKey], CURLOPT_POSTFIELDS => $post, CURLOPT_TIMEOUT => 300]);
        $raw = curl_exec($ch); $err = curl_error($ch); curl_close($ch);
        if ($err) throw new \RuntimeException("OpenAI transcription curl error: {$err}");
        $json = json_decode($raw, true);
        if (!$json) throw new \RuntimeException("OpenAI transcription invalid JSON: {$raw}");
        if (isset($json['error'])) throw new \RuntimeException('OpenAI transcription error: ' . json_encode($json['error'], JSON_UNESCAPED_UNICODE));
        return trim($json['text'] ?? '');
    }

    public function analyze(string $transcript): array
    {
        $model = AppSettings::get('openai_analysis_model', Env::get('OPENAI_ANALYSIS_MODEL', 'gpt-4o-mini')) ?: 'gpt-4o-mini';
        $prompt = EvaluationPrompt::build($transcript);
        $schema = EvaluationPrompt::schema();
        file_put_contents(__DIR__ . '/../../logs/openai-requests.log', date('Y-m-d H:i:s') . " endpoint=chat/completions model={$model} transcript_chars=" . mb_strlen($transcript) . " prompt_chars=" . mb_strlen($prompt) . "\n", FILE_APPEND);
        $payload = ['model' => $model, 'messages' => [['role' => 'system', 'content' => 'Ты возвращаешь только валидный JSON по заданной JSON Schema.'], ['role' => 'user', 'content' => $prompt]], 'response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'call_evaluation_binary', 'strict' => true, 'schema' => $schema]], 'temperature' => 0.1];
        $ch = curl_init('https://api.openai.com/v1/chat/completions');
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $this->apiKey, 'Content-Type: application/json'], CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE), CURLOPT_TIMEOUT => 300]);
        $raw = curl_exec($ch); $err = curl_error($ch); curl_close($ch);
        if ($err) throw new \RuntimeException("OpenAI analysis curl error: {$err}");
        $json = json_decode($raw, true);
        if (!$json) throw new \RuntimeException("OpenAI analysis invalid JSON: {$raw}");
        if (isset($json['error'])) throw new \RuntimeException('OpenAI analysis error: ' . json_encode($json['error'], JSON_UNESCAPED_UNICODE));
        $usage = $json['usage'] ?? [];
        file_put_contents(__DIR__ . '/../../logs/openai-usage.log', date('Y-m-d H:i:s') . " model={$model} prompt_tokens=" . ($usage['prompt_tokens'] ?? 'null') . " completion_tokens=" . ($usage['completion_tokens'] ?? 'null') . " total_tokens=" . ($usage['total_tokens'] ?? 'null') . "\n", FILE_APPEND);
        $content = $json['choices'][0]['message']['content'] ?? null;
        if (!$content) throw new \RuntimeException("OpenAI analysis empty content: {$raw}");
        $result = json_decode($content, true);
        if (!$result) throw new \RuntimeException("OpenAI analysis content is not JSON: {$content}");
        return $this->normalizeBinaryScores($result);
    }

    private function normalizeBinaryScores(array $result): array
    {
        $scores = $result['scores'] ?? [];
        $total = 0;
        foreach (['contact', 'speech', 'programming', 'qualification', 'offer', 'closing'] as $key) {
            $scores[$key] = ((int)($scores[$key] ?? 0)) === 1 ? 1 : 0;
            $total += $scores[$key];
        }
        $scores['total'] = $total;
        return ['summary' => (string)($result['summary'] ?? ''), 'scores' => $scores, 'criteria_explanations' => $result['criteria_explanations'] ?? [], 'mistakes' => array_values($result['mistakes'] ?? []), 'recommendations' => array_values($result['recommendations'] ?? [])];
    }
}
