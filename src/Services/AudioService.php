<?php

namespace App\Services;

use App\Config\Env;

class AudioService
{
    public function downloadFromBitrix(string $downloadUrl, int $dealId, string $fileName = 'audio'): string
    {
        if (!filter_var($downloadUrl, FILTER_VALIDATE_URL)) {
            throw new \RuntimeException('Invalid Bitrix download URL');
        }

        $maxMb = Env::int('MAX_AUDIO_MB', 25);
        $allowed = ['mp3', 'mp4', 'mpeg', 'mpga', 'm4a', 'wav', 'webm', 'flac', 'ogg'];

        $originalExt = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

        if ($originalExt && in_array($originalExt, $allowed, true)) {
            $ext = $originalExt;
        } else {
            $ext = $this->detectExtensionFromUrl($downloadUrl);
        }

        if (!$ext || !in_array($ext, $allowed, true)) {
            $ext = 'm4a';
        }

        $storageDir = __DIR__ . '/../../storage/audio';

        if (!is_dir($storageDir)) {
            mkdir($storageDir, 0775, true);
        }

        $target = $storageDir . '/deal_' . $dealId . '_' . time() . '.' . $ext;
        $fp = fopen($target, 'w');

        if (!$fp) {
            throw new \RuntimeException('Cannot create audio file: ' . $target);
        }

        $ch = curl_init($downloadUrl);
        curl_setopt_array($ch, [
            CURLOPT_FILE => $fp,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 300,
            CURLOPT_MAXFILESIZE => $maxMb * 1024 * 1024,
            CURLOPT_USERAGENT => 'BuildAI-Bitrix-OpenAI/1.0',
        ]);

        $ok = curl_exec($ch);
        $err = curl_error($ch);
        $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $contentType = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        curl_close($ch);
        fclose($fp);

        if (!$ok || $http >= 400) {
            @unlink($target);
            throw new \RuntimeException("Audio download failed. HTTP={$http}; {$err}");
        }

        if (!file_exists($target) || filesize($target) === 0) {
            @unlink($target);
            throw new \RuntimeException('Downloaded audio is empty');
        }

        if (filesize($target) > $maxMb * 1024 * 1024) {
            @unlink($target);
            throw new \RuntimeException("Audio file exceeds {$maxMb} MB");
        }

        $firstBytes = file_get_contents($target, false, null, 0, 500);
        $firstBytesHex = bin2hex(file_get_contents($target, false, null, 0, 32));

        if (
            stripos($firstBytes, '<html') !== false ||
            stripos($firstBytes, '<!doctype') !== false ||
            stripos($firstBytes, 'access denied') !== false ||
            stripos($firstBytes, 'authorization') !== false ||
            stripos($firstBytes, 'login') !== false
        ) {
            file_put_contents(
                __DIR__ . '/../../logs/audio-invalid.log',
                date('Y-m-d H:i:s') . "\n" .
                "deal_id={$dealId}\n" .
                "reason=downloaded_file_is_not_audio\n" .
                "original_file_name={$fileName}\n" .
                "download_url={$downloadUrl}\n" .
                "content_type={$contentType}\n" .
                "saved_as={$target}\n" .
                "size=" . filesize($target) . "\n" .
                "first_bytes=" . substr($firstBytes, 0, 300) . "\n" .
                "-----------------------------\n",
                FILE_APPEND
            );

            @unlink($target);
            throw new \RuntimeException('Downloaded file is not audio. Bitrix returned HTML/login/error page.');
        }

        $localMime = function_exists('mime_content_type') ? mime_content_type($target) : 'unknown';

        file_put_contents(
            __DIR__ . '/../../logs/audio-download.log',
            date('Y-m-d H:i:s') . "\n" .
            "deal_id={$dealId}\n" .
            "original_file_name={$fileName}\n" .
            "original_ext={$originalExt}\n" .
            "selected_ext={$ext}\n" .
            "download_url={$downloadUrl}\n" .
            "content_type={$contentType}\n" .
            "local_mime={$localMime}\n" .
            "first_bytes_hex={$firstBytesHex}\n" .
            "saved_as={$target}\n" .
            "size=" . filesize($target) . "\n" .
            "-----------------------------\n",
            FILE_APPEND
        );

        return $target;
    }

    public function download(string $url, int $dealId, string $fileName = 'audio'): string
    {
        return $this->downloadFromBitrix($url, $dealId, $fileName);
    }

    private function detectExtensionFromUrl(string $url): ?string
    {
        $path = parse_url($url, PHP_URL_PATH);
        if (!$path) {
            return null;
        }
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        return $ext ?: null;
    }
}
