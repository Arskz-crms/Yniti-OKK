<?php

namespace App\Services;

use App\Config\Env;
use App\Config\AppSettings;
use App\Prompts\EvaluationPrompt;

class GeminiService
{
    private string $apiKey;
    private string $model;

    public function __construct()
    {
        $this->apiKey = AppSettings::get('gemini_api_key', Env::get('GEMINI_API_KEY'));
        if (!$this->apiKey) throw new \RuntimeException('GEMINI_API_KEY is empty');
        $this->model = AppSettings::get('gemini_transcribe_model', Env::get('GEMINI_TRANSCRIBE_MODEL', 'gemini-3.5-flash')) ?: 'gemini-3.5-flash';
    }

    public function transcribe(string $audioPath): string
    {
        if (!file_exists($audioPath)) throw new \RuntimeException("Gemini audio file not found: {$audioPath}");
        $mime = $this->detectMime($audioPath);
        file_put_contents(__DIR__ . '/../../logs/gemini-requests.log', date('Y-m-d H:i:s') . "\naction=transcribe\nmodel={$this->model}\naudio_path={$audioPath}\nsize=" . filesize($audioPath) . "\nmime={$mime}\n-----------------------------\n", FILE_APPEND);
        $file = $this->uploadFile($audioPath, $mime);
        $uri = $file['uri'] ?? null;
        if (!$uri) throw new \RuntimeException('Gemini upload succeeded but file.uri is empty');
        $text = $this->generateTranscript($uri, $file['mimeType'] ?? $mime);
        if (trim($text) === '') throw new \RuntimeException('Gemini transcript is empty');
        return trim($text);
    }

    public function analyze(string $transcript): array
    {
        $model = AppSettings::get('gemini_analysis_model', Env::get('GEMINI_ANALYSIS_MODEL', $this->model)) ?: $this->model;
        $prompt = EvaluationPrompt::build($transcript);
        $schema = EvaluationPrompt::schema();

        file_put_contents(__DIR__ . '/../../logs/gemini-requests.log', date('Y-m-d H:i:s') . "\naction=analysis\nmodel={$model}\ntranscript_chars=" . mb_strlen($transcript) . "\nprompt_chars=" . mb_strlen($prompt) . "\n-----------------------------\n", FILE_APPEND);

        $payload = [
            'contents' => [
                [
                    'parts' => [
                        [
                            'text' => $prompt . "\n\nВерни только JSON, который строго соответствует этой JSON Schema:\n" . json_encode($schema, JSON_UNESCAPED_UNICODE),
                        ],
                    ],
                ],
            ],
            'generationConfig' => [
                'temperature' => 0.1,
                'response_mime_type' => 'application/json',
            ],
        ];

        $responseData = $this->generateContentWithFallback($model, $payload, 300, 'analysis');
        $response = $responseData['response'];

        $json = json_decode($response, true);
        if (!is_array($json)) throw new \RuntimeException("Gemini analysis invalid JSON: {$response}");
        if (!empty($json['error'])) throw new \RuntimeException('Gemini analysis error: ' . json_encode($json['error'], JSON_UNESCAPED_UNICODE));

        $content = $json['candidates'][0]['content']['parts'][0]['text'] ?? '';
        if (!$content) throw new \RuntimeException("Gemini analysis empty content: {$response}");

        $result = json_decode($content, true);
        if (!is_array($result)) throw new \RuntimeException("Gemini analysis content is not JSON: {$content}");

        return $this->normalizeBinaryScores($result);
    }

    private function uploadFile(string $path, string $mime): array
    {
        $size = filesize($path);
        $metadata = json_encode(['file' => ['display_name' => basename($path)]], JSON_UNESCAPED_UNICODE);
        $ch = curl_init('https://generativelanguage.googleapis.com/upload/v1beta/files');
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => ['x-goog-api-key: ' . $this->apiKey, 'X-Goog-Upload-Protocol: resumable', 'X-Goog-Upload-Command: start', 'X-Goog-Upload-Header-Content-Length: ' . $size, 'X-Goog-Upload-Header-Content-Type: ' . $mime, 'Content-Type: application/json'], CURLOPT_POSTFIELDS => $metadata, CURLOPT_TIMEOUT => 120]);
        $raw = curl_exec($ch); $err = curl_error($ch); $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE); $http = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        if ($err) throw new \RuntimeException("Gemini upload start curl error: {$err}");
        if ($http >= 400 || !$raw) throw new \RuntimeException("Gemini upload start failed. HTTP={$http}; response={$raw}");
        $uploadUrl = $this->extractHeader(substr($raw, 0, $headerSize), 'x-goog-upload-url');
        if (!$uploadUrl) throw new \RuntimeException('Gemini upload URL not found.');
        $ch = curl_init($uploadUrl);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Content-Length: ' . $size, 'X-Goog-Upload-Offset: 0', 'X-Goog-Upload-Command: upload, finalize'], CURLOPT_POSTFIELDS => file_get_contents($path), CURLOPT_TIMEOUT => 600]);
        $response = curl_exec($ch); $err = curl_error($ch); $http = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        if ($err) throw new \RuntimeException("Gemini upload bytes curl error: {$err}");
        if ($http >= 400 || !$response) throw new \RuntimeException("Gemini upload bytes failed. HTTP={$http}; response={$response}");
        $json = json_decode($response, true);
        if (!is_array($json)) throw new \RuntimeException("Gemini upload invalid JSON: {$response}");
        if (!empty($json['error'])) throw new \RuntimeException('Gemini upload error: ' . json_encode($json['error'], JSON_UNESCAPED_UNICODE));
        $file = $json['file'] ?? null;
        if (!$file || empty($file['uri'])) throw new \RuntimeException("Gemini upload file.uri missing: {$response}");
        file_put_contents(__DIR__ . '/../../logs/gemini-upload.log', date('Y-m-d H:i:s') . "\nname=" . ($file['name'] ?? '') . "\nuri=" . ($file['uri'] ?? '') . "\nmimeType=" . ($file['mimeType'] ?? '') . "\nsizeBytes=" . ($file['sizeBytes'] ?? '') . "\nstate=" . ($file['state'] ?? '') . "\n-----------------------------\n", FILE_APPEND);
        return $file;
    }

    private function generateTranscript(string $uri, string $mime): string
    {
        $payload = ['contents' => [['parts' => [['file_data' => ['mime_type' => $mime, 'file_uri' => $uri]], ['text' => 'Сделай точную расшифровку аудиозаписи на языке оригинала. Верни только текст расшифровки. Не добавляй оценку, выводы, markdown, заголовки или комментарии.']]]], 'generationConfig' => ['temperature' => 0.0]];
        $responseData = $this->generateContentWithFallback($this->model, $payload, 600, 'transcribe');
        $response = $responseData['response'];
        $usedModel = $responseData['model'];
        $json = json_decode($response, true);
        if (!is_array($json)) throw new \RuntimeException("Gemini generateContent invalid JSON: {$response}");
        if (!empty($json['error'])) throw new \RuntimeException('Gemini generateContent error: ' . json_encode($json['error'], JSON_UNESCAPED_UNICODE));
        $text = $json['candidates'][0]['content']['parts'][0]['text'] ?? '';
        file_put_contents(__DIR__ . '/../../logs/gemini-transcript.log', date('Y-m-d H:i:s') . "\nmodel={$usedModel}\nfile_uri={$uri}\nmime={$mime}\ntranscript_length=" . mb_strlen($text) . "\n-----------------------------\n", FILE_APPEND);
        return $text;
    }

    private function generateContentWithFallback(string $model, array $payload, int $timeout, string $action): array
    {
        $models = array_values(array_unique(array_filter([$model, 'gemini-3.5-flash', 'gemini-flash-latest'])));
        $lastError = null;
        $retryableHttpCodes = [429, 503];

        foreach ($models as $candidate) {
            for ($attempt = 1; $attempt <= 3; $attempt++) {
                $url = "https://generativelanguage.googleapis.com/v1beta/models/{$candidate}:generateContent";
                $ch = curl_init($url);
                curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['x-goog-api-key: ' . $this->apiKey, 'Content-Type: application/json'], CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE), CURLOPT_TIMEOUT => $timeout]);
                $response = curl_exec($ch); $err = curl_error($ch); $http = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);

                if ($err) throw new \RuntimeException("Gemini generateContent curl error: {$err}");

                if ($http < 400 && $response) {
                    return ['model' => $candidate, 'response' => $response];
                }

                $lastError = "HTTP={$http}; response={$response}";
                file_put_contents(__DIR__ . '/../../logs/gemini-requests.log', date('Y-m-d H:i:s') . "\naction={$action}_fallback\nfailed_model={$candidate}\nattempt={$attempt}\n{$lastError}\n-----------------------------\n", FILE_APPEND);

                if (!in_array($http, $retryableHttpCodes, true)) {
                    break;
                }

                sleep($attempt * 5);
            }

            if (!in_array($http ?? 0, array_merge([404], $retryableHttpCodes), true)) {
                break;
            }
        }

        throw new \RuntimeException("Gemini generateContent failed. {$lastError}");
    }

    private function extractHeader(string $headers, string $name): ?string
    {
        foreach (explode("\n", $headers) as $line) {
            $line = trim($line);
            if (stripos($line, $name . ':') === 0) return trim(substr($line, strlen($name) + 1));
        }
        return null;
    }

    private function detectMime(string $path): string
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        return match ($ext) {
            'mp3', 'mpeg', 'mpga' => 'audio/mpeg',
            'm4a', 'mp4' => 'audio/mp4',
            'wav' => 'audio/wav',
            'webm' => 'audio/webm',
            'ogg' => 'audio/ogg',
            'flac' => 'audio/flac',
            default => function_exists('mime_content_type') ? (mime_content_type($path) ?: 'audio/mp4') : 'audio/mp4',
        };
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
