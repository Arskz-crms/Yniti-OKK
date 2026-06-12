<?php

namespace App\Services;

use App\Config\Env;
use App\Repositories\TenantRepository;

class BitrixService
{
    public function __construct(private array $tenant) {}

    public function call(string $method, array $params = [])
    {
        $this->refreshIfNeeded();
        $url = 'https://' . $this->tenant['domain'] . '/rest/' . $method . '.json';
        $params['auth'] = $this->tenant['access_token'];

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POSTFIELDS => http_build_query($params),
            CURLOPT_TIMEOUT => 90,
        ]);

        $raw = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);

        if ($err) {
            throw new \RuntimeException("Bitrix curl error: {$err}");
        }

        $json = json_decode($raw, true);

        if (!is_array($json)) {
            throw new \RuntimeException("Bitrix invalid response: {$raw}");
        }

        if (isset($json['error'])) {
            throw new \RuntimeException("Bitrix error {$json['error']}: " . ($json['error_description'] ?? ''));
        }

        return $json['result'] ?? null;
    }

    private function refreshIfNeeded(): void
    {
        if (!empty($this->tenant['expires_at']) && strtotime($this->tenant['expires_at']) > time() + 300) {
            return;
        }

        if (empty($this->tenant['refresh_token'])) {
            return;
        }

        $params = [
            'grant_type' => 'refresh_token',
            'client_id' => Env::get('BITRIX_CLIENT_ID'),
            'client_secret' => Env::get('BITRIX_CLIENT_SECRET'),
            'refresh_token' => $this->tenant['refresh_token'],
        ];

        $raw = file_get_contents('https://oauth.bitrix.info/oauth/token/?' . http_build_query($params));
        $json = json_decode($raw, true);

        if (!$json || empty($json['access_token'])) {
            throw new \RuntimeException('Bitrix token refresh failed: ' . $raw);
        }

        (new TenantRepository())->updateTokens(
            (int)$this->tenant['id'],
            $json['access_token'],
            $json['refresh_token'] ?? null,
            (int)($json['expires_in'] ?? 3600)
        );

        $this->tenant['access_token'] = $json['access_token'];
        $this->tenant['refresh_token'] = $json['refresh_token'] ?? $this->tenant['refresh_token'];
        $this->tenant['expires_at'] = date('Y-m-d H:i:s', time() + (int)($json['expires_in'] ?? 3600));
    }

    public function getDeal(int $dealId): array
    {
        $result = $this->call('crm.deal.get', ['id' => $dealId]);

        if (!is_array($result)) {
            throw new \RuntimeException('Deal not found or invalid crm.deal.get response');
        }

        return $result;
    }

    public function getCurrentUserId(): ?int
    {
        $result = $this->call('user.current');
        $userId = $result['ID'] ?? $result['id'] ?? null;
        return $userId ? (int)$userId : null;
    }

    public function addCurrentUserToDealObservers(int $dealId): void
    {
        $userId = $this->getCurrentUserId();
        if (!$userId) {
            throw new \RuntimeException('Cannot detect current Bitrix user');
        }

        $deal = $this->getDeal($dealId);
        $observers = $deal['OBSERVER_IDS'] ?? $deal['observer_ids'] ?? [];
        if (!is_array($observers)) {
            $observers = [];
        }

        $observers = array_values(array_unique(array_filter(array_map('intval', $observers))));
        if (!in_array($userId, $observers, true)) {
            $observers[] = $userId;
        }

        if (empty($observers)) {
            $observers = [$userId];
        }

        $this->updateDeal($dealId, ['OBSERVER_IDS' => $observers]);
    }

    public function addCurrentUserToChat(string $dialogId): void
    {
        $userId = $this->getCurrentUserId();
        if (!$userId) {
            throw new \RuntimeException('Cannot detect current Bitrix user');
        }

        $chatId = preg_replace('/^chat/i', '', $dialogId);
        if (!$chatId || !preg_match('/^\d+$/', $chatId)) {
            throw new \RuntimeException('Cannot detect numeric chat id from dialog_id=' . $dialogId);
        }

        $this->call('im.chat.user.add', ['CHAT_ID' => (int)$chatId, 'USERS' => [$userId]]);
    }

    public function updateDeal(int $dealId, array $fields): void
    {
        $result = $this->call('crm.deal.update', ['id' => $dealId, 'fields' => $fields]);

        if ($result !== true && $result !== 1 && $result !== '1') {
            throw new \RuntimeException('crm.deal.update failed');
        }
    }
}
