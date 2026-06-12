<?php

namespace App\Repositories;

use App\Database\Connection;

class AnalysisRepository
{
    public function wasFileProcessed(int $tenantId, int $dealId, string $fileId): bool
    {
        $stmt = Connection::get()->prepare('
            SELECT id FROM analysis_results
            WHERE tenant_id = :tenant_id AND deal_id = :deal_id AND bitrix_file_id = :file_id
            LIMIT 1
        ');
        $stmt->execute(['tenant_id' => $tenantId, 'deal_id' => $dealId, 'file_id' => $fileId]);
        return (bool)$stmt->fetch();
    }

    public function save(int $tenantId, int $dealId, string $fileId, string $audioFileName, string $transcript, array $response): void
    {
        $total = (int)($response['scores']['total'] ?? 0);
        $existing = $this->findExisting($tenantId, $dealId, $fileId);

        if ($existing) {
            $stmt = Connection::get()->prepare("
                UPDATE analysis_results
                SET audio_file_name = :audio_file_name,
                    transcript = :transcript,
                    response = :response,
                    total_score = :total_score,
                    scoring_type = 'binary',
                    max_score = 6,
                    updated_at = CURRENT_TIMESTAMP
                WHERE id = :id
            ");
            $stmt->execute([
                'id' => $existing['id'],
                'audio_file_name' => $audioFileName,
                'transcript' => $transcript,
                'response' => json_encode($response, JSON_UNESCAPED_UNICODE),
                'total_score' => $total,
            ]);
            return;
        }

        $stmt = Connection::get()->prepare("
            INSERT INTO analysis_results(
                tenant_id, deal_id, bitrix_file_id, audio_file_name, transcript, response,
                total_score, scoring_type, max_score, created_at, updated_at
            )
            VALUES(
                :tenant_id, :deal_id, :file_id, :audio_file_name, :transcript, :response,
                :total_score, 'binary', 6, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
            )
        ");
        $stmt->execute([
            'tenant_id' => $tenantId,
            'deal_id' => $dealId,
            'file_id' => $fileId,
            'audio_file_name' => $audioFileName,
            'transcript' => $transcript,
            'response' => json_encode($response, JSON_UNESCAPED_UNICODE),
            'total_score' => $total,
        ]);
    }

    public function latestForDeal(int $tenantId, int $dealId): ?array
    {
        $stmt = Connection::get()->prepare('
            SELECT * FROM analysis_results
            WHERE tenant_id = :tenant_id AND deal_id = :deal_id
            ORDER BY updated_at DESC, id DESC
            LIMIT 1
        ');
        $stmt->execute(['tenant_id' => $tenantId, 'deal_id' => $dealId]);
        return $stmt->fetch() ?: null;
    }

    private function findExisting(int $tenantId, int $dealId, string $fileId): ?array
    {
        $stmt = Connection::get()->prepare('
            SELECT * FROM analysis_results
            WHERE tenant_id = :tenant_id AND deal_id = :deal_id AND bitrix_file_id = :file_id
            LIMIT 1
        ');
        $stmt->execute(['tenant_id' => $tenantId, 'deal_id' => $dealId, 'file_id' => $fileId]);
        return $stmt->fetch() ?: null;
    }
}
