<?php

namespace App\Services;

use App\Config\Env;
use App\Utils\Logger;

class BitrixChatAudioService
{
    public function __construct(private BitrixService $bitrix) {}

    public function findLatestAudioForDeal(int $dealId, ?string $sourceDialogId = null): array
    {
        $this->ensureCurrentUserHasDealAccess($dealId);
        $dialogIds = $this->getCandidateDialogIds($dealId, $sourceDialogId);
        if (empty($dialogIds)) {
            throw new \RuntimeException('Deal chat not found for deal_id=' . $dealId);
        }

        foreach ($dialogIds as $dialogId) {
            try {
                $this->tryAddCurrentUserToChat($dialogId, $dealId);
                $messagesResult = $this->bitrix->call('im.dialog.messages.get', [
                    'DIALOG_ID' => $dialogId,
                    'LIMIT' => (int)Env::get('BITRIX_CHAT_MESSAGE_LIMIT', '100'),
                ]);

                Logger::info('Bitrix chat messages loaded', [
                    'deal_id' => $dealId,
                    'dialog_id' => $dialogId,
                    'result_keys' => is_array($messagesResult) ? array_keys($messagesResult) : [],
                ]);

                $files = $this->extractAudioFiles($messagesResult);
                if (empty($files)) {
                    Logger::info('No audio files in dialog', ['deal_id' => $dealId, 'dialog_id' => $dialogId]);
                    continue;
                }

                usort($files, fn($a, $b) => ($b['message_date_ts'] ?? 0) <=> ($a['message_date_ts'] ?? 0));

                $file = $files[0];
                $fileInfo = $this->getFileInfo((string)$file['id']);
                $downloadUrl = $fileInfo['DOWNLOAD_URL'] ?? $fileInfo['downloadUrl'] ?? $fileInfo['download_url'] ?? null;
                $fileName = $fileInfo['NAME'] ?? $fileInfo['name'] ?? $file['name'] ?? ('audio_' . $file['id'] . '.m4a');

                if (!$downloadUrl) {
                    throw new \RuntimeException('DOWNLOAD_URL not found for file_id=' . $file['id']);
                }

                file_put_contents(
                    __DIR__ . '/../../logs/bitrix-audio-found.log',
                    date('Y-m-d H:i:s') . "\n" .
                    "deal_id={$dealId}\n" .
                    "dialog_id={$dialogId}\n" .
                    "file_id=" . ($file['id'] ?? '') . "\n" .
                    "file_name={$fileName}\n" .
                    "download_url={$downloadUrl}\n" .
                    "file_info=" . json_encode($fileInfo, JSON_UNESCAPED_UNICODE) . "\n" .
                    "-----------------------------\n",
                    FILE_APPEND
                );

                return [
                    'file_id' => (string)$file['id'],
                    'name' => $fileName,
                    'download_url' => $downloadUrl,
                    'dialog_id' => $dialogId,
                    'file_info' => $fileInfo,
                ];
            } catch (\Throwable $e) {
                Logger::error('Bitrix dialog audio lookup failed', [
                    'deal_id' => $dealId,
                    'dialog_id' => $dialogId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        throw new \RuntimeException('Audio file not found in deal chat.');
    }

    private function getCandidateDialogIds(int $dealId, ?string $sourceDialogId = null): array
    {
        $dialogIds = [];

        if ($sourceDialogId) {
            $dialogIds[] = $this->normalizeDialogId($sourceDialogId);
        }

        $variants = [
            ['ENTITY_TYPE' => 'CRM', 'ENTITY_ID' => 'DEAL|' . $dealId],
            ['ENTITY_TYPE' => 'CRM', 'ENTITY_ID' => 'DEAL_' . $dealId],
            ['ENTITY_TYPE' => 'CRM', 'ENTITY_ID' => (string)$dealId],
        ];

        foreach ($variants as $params) {
            try {
                $chat = $this->bitrix->call('im.chat.get', $params);
                Logger::info('im.chat.get result', ['deal_id' => $dealId, 'params' => $params, 'result' => $chat]);
                $chatId = $chat['ID'] ?? $chat['id'] ?? $chat['CHAT_ID'] ?? null;
                if ($chatId) {
                    $dialogIds[] = 'chat' . $chatId;
                    $dialogIds[] = (string)$chatId;
                }
            } catch (\Throwable $e) {
                Logger::error('im.chat.get failed', ['deal_id' => $dealId, 'params' => $params, 'error' => $e->getMessage()]);
            }
        }

        return array_values(array_unique($dialogIds));
    }

    private function ensureCurrentUserHasDealAccess(int $dealId): void
    {
        try {
            $this->bitrix->addCurrentUserToDealObservers($dealId);
            Logger::info('Current Bitrix user added to deal observers', ['deal_id' => $dealId]);
        } catch (\Throwable $e) {
            Logger::error('Failed to add current Bitrix user to deal observers', ['deal_id' => $dealId, 'error' => $e->getMessage()]);
        }
    }

    private function tryAddCurrentUserToChat(string $dialogId, int $dealId): void
    {
        try {
            $this->bitrix->addCurrentUserToChat($dialogId);
            Logger::info('Current Bitrix user added to chat', ['deal_id' => $dealId, 'dialog_id' => $dialogId]);
        } catch (\Throwable $e) {
            Logger::error('Failed to add current Bitrix user to chat', ['deal_id' => $dealId, 'dialog_id' => $dialogId, 'error' => $e->getMessage()]);
        }
    }

    private function normalizeDialogId(string $dialogId): string
    {
        $dialogId = trim($dialogId);
        if (preg_match('/^\d+$/', $dialogId)) {
            return 'chat' . $dialogId;
        }

        return $dialogId;
    }

    private function extractAudioFiles(array $messagesResult): array
    {
        $allowed = Env::list('AUDIO_EXTENSIONS', ['mp3', 'wav', 'm4a', 'mp4', 'mpeg', 'mpga', 'webm', 'ogg', 'flac']);
        $messages = $messagesResult['messages'] ?? $messagesResult['MESSAGES'] ?? [];
        if (isset($messagesResult[0]) && is_array($messagesResult[0])) {
            $messages = $messagesResult;
        }

        $found = [];
        foreach ($messages as $message) {
            $ts = $this->messageTimestamp($message);
            $containers = [];
            if (!empty($message['files'])) $containers[] = $message['files'];
            if (!empty($message['FILES'])) $containers[] = $message['FILES'];
            if (!empty($message['params']['FILE_ID'])) $containers[] = (array)$message['params']['FILE_ID'];
            if (!empty($message['PARAMS']['FILE_ID'])) $containers[] = (array)$message['PARAMS']['FILE_ID'];

            foreach ($containers as $container) {
                foreach ($container as $key => $file) {
                    if (!is_array($file)) $file = ['id' => $file, 'name' => 'file_' . $file];
                    $id = $file['id'] ?? $file['ID'] ?? $file['file_id'] ?? $file['FILE_ID'] ?? $key ?? null;
                    $name = $file['name'] ?? $file['NAME'] ?? $file['file_name'] ?? $file['FILE_NAME'] ?? '';
                    if (!$id) continue;

                    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                    if ($ext && in_array($ext, $allowed, true)) {
                        $found[] = ['id' => (string)$id, 'name' => $name, 'message_date_ts' => $ts];
                        continue;
                    }

                    try {
                        $info = $this->getFileInfo((string)$id);
                        $realName = $info['NAME'] ?? $info['name'] ?? $name;
                        $realExt = strtolower(pathinfo($realName, PATHINFO_EXTENSION));
                        if ($realExt && in_array($realExt, $allowed, true)) {
                            $found[] = ['id' => (string)$id, 'name' => $realName, 'message_date_ts' => $ts];
                        }
                    } catch (\Throwable $e) {
                        Logger::error('disk.file.get failed while checking file', [
                            'file_id' => $id,
                            'name' => $name,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            }
        }

        return $found;
    }

    private function getFileInfo(string $fileId): array
    {
        $result = $this->bitrix->call('disk.file.get', ['id' => $fileId]);
        if (!is_array($result)) {
            throw new \RuntimeException('Invalid disk.file.get response for file_id=' . $fileId);
        }
        return $result;
    }

    private function messageTimestamp(array $message): int
    {
        $date = $message['date'] ?? $message['DATE'] ?? $message['date_create'] ?? $message['DATE_CREATE'] ?? null;
        if (is_numeric($date)) return (int)$date;
        if (is_string($date)) {
            $ts = strtotime($date);
            if ($ts) return $ts;
        }
        return 0;
    }
}
