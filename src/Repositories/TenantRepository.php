<?php

namespace App\Repositories;

use App\Database\Connection;

class TenantRepository
{
    public function findByDomain(string $domain): ?array
    {
        $domain = $this->normalizeDomain($domain);
        $stmt = Connection::get()->prepare('SELECT * FROM tenants WHERE domain = :domain LIMIT 1');
        $stmt->execute(['domain' => $domain]);
        return $stmt->fetch() ?: null;
    }

    public function findById(int $id): ?array
    {
        $stmt = Connection::get()->prepare('SELECT * FROM tenants WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        return $stmt->fetch() ?: null;
    }

    public function upsertFromAuth(array $auth, ?string $fallbackDomain = null): array
    {
        $domain = $auth['domain'] ?? $auth['DOMAIN'] ?? $fallbackDomain ?? null;

        if (!$domain && !empty($auth['client_endpoint'])) {
            $domain = parse_url($auth['client_endpoint'], PHP_URL_HOST);
        }

        if (!$domain) {
            $domain = $_REQUEST['DOMAIN'] ?? $_REQUEST['domain'] ?? null;
        }

        if (!$domain) {
            throw new \RuntimeException('Cannot detect Bitrix domain');
        }

        $domain = $this->normalizeDomain($domain);
        $accessToken = $auth['access_token'] ?? null;
        $refreshToken = $auth['refresh_token'] ?? null;
        $memberId = $auth['member_id'] ?? null;
        $expiresAt = isset($auth['expires_in']) ? date('Y-m-d H:i:s', time() + (int)$auth['expires_in']) : null;

        $existing = $this->findByDomain($domain);

        if ($existing) {
            $stmt = Connection::get()->prepare('
                UPDATE tenants
                SET member_id = COALESCE(:member_id, member_id),
                    access_token = COALESCE(:access_token, access_token),
                    refresh_token = COALESCE(:refresh_token, refresh_token),
                    expires_at = COALESCE(:expires_at, expires_at),
                    updated_at = CURRENT_TIMESTAMP
                WHERE domain = :domain
            ');
            $stmt->execute([
                'domain' => $domain,
                'member_id' => $memberId,
                'access_token' => $accessToken,
                'refresh_token' => $refreshToken,
                'expires_at' => $expiresAt,
            ]);
            return $this->findByDomain($domain);
        }

        $stmt = Connection::get()->prepare('
            INSERT INTO tenants(domain, member_id, access_token, refresh_token, expires_at, created_at, updated_at)
            VALUES(:domain, :member_id, :access_token, :refresh_token, :expires_at, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
        ');
        $stmt->execute([
            'domain' => $domain,
            'member_id' => $memberId,
            'access_token' => $accessToken,
            'refresh_token' => $refreshToken,
            'expires_at' => $expiresAt,
        ]);

        return $this->findByDomain($domain);
    }

    public function updateTokens(int $tenantId, string $accessToken, ?string $refreshToken, int $expiresIn): void
    {
        $stmt = Connection::get()->prepare('
            UPDATE tenants
            SET access_token = :access_token,
                refresh_token = COALESCE(:refresh_token, refresh_token),
                expires_at = :expires_at,
                updated_at = CURRENT_TIMESTAMP
            WHERE id = :id
        ');
        $stmt->execute([
            'id' => $tenantId,
            'access_token' => $accessToken,
            'refresh_token' => $refreshToken,
            'expires_at' => date('Y-m-d H:i:s', time() + $expiresIn),
        ]);
    }

    private function normalizeDomain(string $domain): string
    {
        $domain = trim($domain);
        $domain = preg_replace('#^https?://#', '', $domain);
        $domain = explode('/', $domain)[0];
        return strtolower($domain);
    }
}
