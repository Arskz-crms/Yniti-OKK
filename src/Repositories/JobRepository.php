<?php

namespace App\Repositories;

use App\Database\Connection;

class JobRepository
{
    public function enqueue(int $tenantId, int $dealId, ?string $sourceDialogId = null): void
    {
        $sourceDialogId = $this->normalizeDialogId($sourceDialogId);
        $existing = $this->findByTenantAndDeal($tenantId, $dealId);

        if ($existing) {
            if ($existing['status'] === 'processing') {
                return;
            }

            $stmt = Connection::get()->prepare(
                "UPDATE jobs
                 SET status = 'pending',
                     attempts = 0,
                     last_error = NULL,
                     source_dialog_id = COALESCE(:source_dialog_id, source_dialog_id),
                     updated_at = CURRENT_TIMESTAMP
                 WHERE id = :id"
            );
            $stmt->execute(['id' => $existing['id'], 'source_dialog_id' => $sourceDialogId]);
            return;
        }

        $stmt = Connection::get()->prepare(
            "INSERT INTO jobs(tenant_id, deal_id, source_dialog_id, status, attempts, created_at, updated_at)
             VALUES(:tenant_id, :deal_id, :source_dialog_id, 'pending', 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $stmt->execute(['tenant_id' => $tenantId, 'deal_id' => $dealId, 'source_dialog_id' => $sourceDialogId]);
    }

    private function findByTenantAndDeal(int $tenantId, int $dealId): ?array
    {
        $stmt = Connection::get()->prepare(
            'SELECT * FROM jobs WHERE tenant_id = :tenant_id AND deal_id = :deal_id LIMIT 1'
        );
        $stmt->execute(['tenant_id' => $tenantId, 'deal_id' => $dealId]);
        return $stmt->fetch() ?: null;
    }

    public function findLatestForDeal(int $tenantId, int $dealId): ?array
    {
        $stmt = Connection::get()->prepare(
            'SELECT * FROM jobs WHERE tenant_id = :tenant_id AND deal_id = :deal_id ORDER BY updated_at DESC, id DESC LIMIT 1'
        );
        $stmt->execute(['tenant_id' => $tenantId, 'deal_id' => $dealId]);
        return $stmt->fetch() ?: null;
    }

    public function nextPending(int $limit = 3): array
    {
        $stmt = Connection::get()->prepare(
            "SELECT * FROM jobs WHERE status = 'pending' ORDER BY created_at ASC LIMIT :limit"
        );
        $stmt->bindValue('limit', $limit, \PDO::PARAM_INT);
        $stmt->execute();
        $jobs = $stmt->fetchAll();

        foreach ($jobs as $job) {
            $upd = Connection::get()->prepare(
                "UPDATE jobs SET status = 'processing', attempts = attempts + 1, updated_at = CURRENT_TIMESTAMP WHERE id = :id"
            );
            $upd->execute(['id' => $job['id']]);
        }

        return $jobs;
    }

    public function markDone(int $id): void
    {
        $stmt = Connection::get()->prepare(
            "UPDATE jobs SET status = 'done', updated_at = CURRENT_TIMESTAMP WHERE id = :id"
        );
        $stmt->execute(['id' => $id]);
    }

    public function markFailed(int $id, string $error, int $attempts): void
    {
        $status = $attempts >= 3 ? 'failed' : 'pending';
        $stmt = Connection::get()->prepare(
            'UPDATE jobs SET status = :status, last_error = :error, updated_at = CURRENT_TIMESTAMP WHERE id = :id'
        );
        $stmt->execute([
            'id' => $id,
            'status' => $status,
            'error' => mb_substr($error, 0, 5000),
        ]);
    }

    private function normalizeDialogId(?string $dialogId): ?string
    {
        $dialogId = trim((string)$dialogId);
        if ($dialogId === '') {
            return null;
        }

        if (preg_match('/^\d+$/', $dialogId)) {
            return 'chat' . $dialogId;
        }

        return $dialogId;
    }
}
