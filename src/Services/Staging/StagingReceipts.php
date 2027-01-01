<?php

declare(strict_types=1);

namespace App\Services\Staging;

use App\Entity\UserSystem\User;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

final readonly class StagingReceipts
{
    public function __construct(private Connection $db)
    {
    }

    public function run(User $user, string $id, string $operation, array $payload, callable $change): array
    {
        $key = ['caller_id' => $user->getID(), 'request_id' => $id];
        $hash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        try {
            return $this->db->transactional(function () use ($key, $operation, $hash, $change): array {
                // Claim before reading any stock. A concurrent retry waits for commit or takes
                // over after rollback. Do not start a MySQL snapshot before the locking reads.
                $this->db->insert('internal_staging_requests', $key + [
                    'operation' => $operation, 'payload_hash' => $hash,
                ]);
                $result = $change();
                $this->db->update('internal_staging_requests', [
                    'receipt' => json_encode($result, JSON_THROW_ON_ERROR),
                ], $key);

                return $result;
            });
        } catch (UniqueConstraintViolationException $e) {
            // PostgreSQL requires the failed transaction to be rolled back before reading.
            $row = $this->lookup($user, $id);
            if (!$row) {
                throw $e;
            }
            if ($row['operation'] !== $operation || $row['payload_hash'] !== $hash) {
                throw new StagingException('payload_conflict');
            }

            return json_decode($row['receipt'], true, flags: JSON_THROW_ON_ERROR);
        }
    }

    public function transfer(User $user, string $id): array
    {
        $row = $this->lookup($user, $id);
        if (!$row || $row['operation'] !== 'transfer') {
            throw new StagingException('not_found');
        }

        return json_decode($row['receipt'], true, flags: JSON_THROW_ON_ERROR);
    }

    private function lookup(User $user, string $id): array|false
    {
        return $this->db->fetchAssociative(
            'SELECT operation, payload_hash, receipt FROM internal_staging_requests WHERE caller_id = ? AND request_id = ?',
            [$user->getID(), $id]
        );
    }
}
